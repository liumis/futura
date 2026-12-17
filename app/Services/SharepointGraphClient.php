<?php

namespace App\Services;

use App\Models\SharepointSetting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SharepointGraphClient
{
    private const GRAPH_BASE = 'https://graph.microsoft.com/v1.0';

    private const UPLOAD_LIMIT_BYTES = 4 * 1024 * 1024;

    public function __construct(
        protected SharepointSetting $settings,
    ) {}

    public static function make(?SharepointSetting $settings = null): self
    {
        return new self($settings ?? SharepointSetting::instance());
    }

    public function uploadBinary(string $folderPath, string $fileName, string $binary): array
    {
        $driveId = $this->resolveDriveId();
        $folderPath = $this->normalizePath($folderPath);
        $fileName = $this->sanitizeFileName($fileName);

        $this->ensureFolderPath($driveId, $folderPath);

        $itemPath = $folderPath === ''
            ? $fileName
            : $folderPath.'/'.$fileName;

        if (strlen($binary) <= self::UPLOAD_LIMIT_BYTES) {
            return $this->simpleUpload($driveId, $itemPath, $binary);
        }

        return $this->sessionUpload($driveId, $itemPath, $binary);
    }

    public function downloadItemContent(string $itemId): string
    {
        $driveId = $this->resolveDriveId();
        $url = self::GRAPH_BASE.'/drives/'.$driveId.'/items/'.$itemId.'/content';

        $response = Http::withToken($this->accessToken())
            ->timeout(120)
            ->withOptions(['allow_redirects' => true])
            ->get($url);

        if (! $response->successful()) {
            $json = null;
            try {
                $json = $response->json();
            } catch (\Throwable) {
                $json = null;
            }

            throw new RuntimeException($this->errorMessage(
                is_array($json) ? $json : null,
                $response->status(),
                'SharePoint file download failed.',
            ));
        }

        $binary = $response->body();
        if ($binary === '') {
            throw new RuntimeException('SharePoint returned an empty file.');
        }

        return $binary;
    }

    /**
     * Convert a SharePoint drive item to PDF via Graph (?format=pdf).
     * Graph returns 302 to a short-lived preauthenticated URL — follow it without the bearer token.
     *
     * Max source size for Graph conversion is 2 MB.
     */
    public function downloadItemContentAsPdf(string $itemId): string
    {
        $driveId = $this->resolveDriveId();
        $url = self::GRAPH_BASE.'/drives/'.$driveId.'/items/'.$itemId.'/content?format=pdf';

        $response = Http::withToken($this->accessToken())
            ->timeout(120)
            ->withOptions(['allow_redirects' => false])
            ->accept('*/*')
            ->get($url);

        if (in_array($response->status(), [301, 302, 303, 307, 308], true)) {
            $location = (string) $response->header('Location');
            if ($location === '') {
                throw new RuntimeException('SharePoint PDF conversion did not return a download URL.');
            }

            $pdfResponse = Http::timeout(120)
                ->withOptions(['allow_redirects' => true])
                ->get($location);

            if (! $pdfResponse->successful()) {
                throw new RuntimeException('SharePoint PDF conversion download failed (HTTP '.$pdfResponse->status().').');
            }

            $binary = $pdfResponse->body();
        } elseif ($response->successful()) {
            $binary = $response->body();
        } else {
            $json = null;
            try {
                $json = $response->json();
            } catch (\Throwable) {
                $json = null;
            }

            throw new RuntimeException($this->errorMessage(
                is_array($json) ? $json : null,
                $response->status(),
                'SharePoint PDF conversion failed.',
            ));
        }

        if ($binary === '' || ! str_starts_with($binary, '%PDF')) {
            throw new RuntimeException('SharePoint PDF conversion returned an invalid file.');
        }

        return $binary;
    }

    /**
     * List children of a drive folder path (relative to drive root).
     *
     * @return list<array{id: string, name: string, webUrl: ?string, isFolder: bool, size: ?int, lastModified: ?string}>
     */
    public function listFolderChildren(string $folderPath, int $top = 200): array
    {
        $driveId = $this->resolveDriveId();
        $folderPath = $this->normalizePath($folderPath);

        $baseUrl = $folderPath === ''
            ? self::GRAPH_BASE.'/drives/'.$driveId.'/root/children'
            : self::GRAPH_BASE.'/drives/'.$driveId.'/root:/'.$this->encodePath($folderPath).':/children';

        $items = [];
        $url = $baseUrl.'?$select=id,name,webUrl,size,lastModifiedDateTime,folder,file&$top='.$top;

        while ($url !== '') {
            $response = $this->http()->get($url);
            if (! $response->successful()) {
                throw new RuntimeException($this->errorMessage(
                    $response->json(),
                    $response->status(),
                    'SharePoint folder listing failed for "'.$folderPath.'".',
                ));
            }

            foreach ($response->json('value') ?? [] as $item) {
                if (! is_array($item) || blank($item['id'] ?? null) || blank($item['name'] ?? null)) {
                    continue;
                }

                $items[] = [
                    'id' => (string) $item['id'],
                    'name' => (string) $item['name'],
                    'webUrl' => filled($item['webUrl'] ?? null) ? (string) $item['webUrl'] : null,
                    'isFolder' => isset($item['folder']),
                    'size' => isset($item['size']) ? (int) $item['size'] : null,
                    'lastModified' => filled($item['lastModifiedDateTime'] ?? null)
                        ? (string) $item['lastModifiedDateTime']
                        : null,
                ];
            }

            $next = $response->json('@odata.nextLink');
            $url = filled($next) ? (string) $next : '';
        }

        return $items;
    }

    /**
     * @return array{id: string, name: string, webUrl: ?string, size: ?int}|null
     */
    public function getItemByPath(string $itemPath): ?array
    {
        $driveId = $this->resolveDriveId();
        $itemPath = $this->normalizePath($itemPath);
        if ($itemPath === '') {
            return null;
        }

        $response = $this->http()->get(
            self::GRAPH_BASE.'/drives/'.$driveId.'/root:/'.$this->encodePath($itemPath)
            .'?$select=id,name,webUrl,size,folder,file'
        );

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful() || blank($response->json('id'))) {
            throw new RuntimeException($this->errorMessage(
                $response->json(),
                $response->status(),
                'SharePoint path lookup failed for "'.$itemPath.'".',
            ));
        }

        $json = $response->json() ?? [];

        return [
            'id' => (string) $json['id'],
            'name' => (string) ($json['name'] ?? basename($itemPath)),
            'webUrl' => filled($json['webUrl'] ?? null) ? (string) $json['webUrl'] : null,
            'size' => isset($json['size']) ? (int) $json['size'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getItem(string $itemId): array
    {
        $driveId = $this->resolveDriveId();
        $url = self::GRAPH_BASE.'/drives/'.$driveId.'/items/'.$itemId
            .'?$select=id,name,webUrl,size,createdDateTime,lastModifiedDateTime,fileSystemInfo';

        $response = $this->http()->get($url);

        if (! $response->successful()) {
            throw new RuntimeException($this->errorMessage(
                $response->json(),
                $response->status(),
                'SharePoint file metadata fetch failed.',
            ));
        }

        return $response->json() ?? [];
    }

    public function deleteItem(string $itemId): void
    {
        $driveId = $this->resolveDriveId();
        $url = self::GRAPH_BASE.'/drives/'.$driveId.'/items/'.$itemId;

        $response = $this->http()->delete($url);

        // 204 No Content = deleted; 404 = already gone.
        if (! $response->successful() && $response->status() !== 404) {
            $json = null;
            try {
                $json = $response->json();
            } catch (\Throwable) {
                $json = null;
            }

            throw new RuntimeException($this->errorMessage(
                is_array($json) ? $json : null,
                $response->status(),
                'SharePoint file delete failed.',
            ));
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function simpleUpload(string $driveId, string $itemPath, string $binary): array
    {
        $encodedPath = $this->encodePath($itemPath);
        $url = self::GRAPH_BASE.'/drives/'.$driveId.'/root:/'.$encodedPath.':/content';

        $response = $this->http()
            ->withBody($binary, 'application/octet-stream')
            ->put($url);

        if (! $response->successful()) {
            throw new RuntimeException($this->errorMessage($response->json(), $response->status(), 'SharePoint file upload failed.'));
        }

        return $response->json() ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    protected function sessionUpload(string $driveId, string $itemPath, string $binary): array
    {
        $encodedPath = $this->encodePath($itemPath);
        $sessionResponse = $this->http()->post(
            self::GRAPH_BASE.'/drives/'.$driveId.'/root:/'.$encodedPath.':/createUploadSession',
            [
                'item' => [
                    '@microsoft.graph.conflictBehavior' => 'replace',
                    'name' => basename(str_replace('\\', '/', $itemPath)),
                ],
            ],
        );

        if (! $sessionResponse->successful()) {
            throw new RuntimeException($this->errorMessage($sessionResponse->json(), $sessionResponse->status(), 'SharePoint upload session failed.'));
        }

        $uploadUrl = (string) ($sessionResponse->json('uploadUrl') ?? '');
        if ($uploadUrl === '') {
            throw new RuntimeException('SharePoint did not return an upload URL.');
        }

        $size = strlen($binary);
        $chunkSize = 320 * 1024 * 10; // 3.2 MB (multiple of 320 KiB)
        $offset = 0;
        $result = null;

        while ($offset < $size) {
            $chunk = substr($binary, $offset, $chunkSize);
            $chunkLength = strlen($chunk);
            $end = $offset + $chunkLength - 1;

            $response = Http::withHeaders([
                'Content-Length' => (string) $chunkLength,
                'Content-Range' => "bytes {$offset}-{$end}/{$size}",
            ])->withBody($chunk, 'application/octet-stream')
                ->put($uploadUrl);

            if (! $response->successful() && $response->status() !== 202) {
                throw new RuntimeException($this->errorMessage($response->json(), $response->status(), 'SharePoint chunked upload failed.'));
            }

            $result = $response->json() ?? [];
            $offset += $chunkLength;
        }

        return is_array($result) ? $result : [];
    }

    /**
     * @return array{id: string, webUrl: ?string}
     */
    public function folderItem(string $folderPath): array
    {
        $driveId = $this->resolveDriveId();
        $folderPath = $this->normalizePath($folderPath);
        $this->ensureFolderPath($driveId, $folderPath);

        $url = $folderPath === ''
            ? self::GRAPH_BASE.'/drives/'.$driveId.'/root?$select=id,webUrl'
            : self::GRAPH_BASE.'/drives/'.$driveId.'/root:/'.$this->encodePath($folderPath).'?$select=id,webUrl';

        $response = $this->http()->get($url);
        if (! $response->successful() || blank($response->json('id'))) {
            throw new RuntimeException($this->errorMessage(
                $response->json(),
                $response->status(),
                'SharePoint folder "'.$folderPath.'" was not found.',
            ));
        }

        return [
            'id' => (string) $response->json('id'),
            'webUrl' => filled($response->json('webUrl')) ? (string) $response->json('webUrl') : null,
        ];
    }

    public function inviteReader(string $itemId, string $email, string $message): void
    {
        $driveId = $this->resolveDriveId();
        $response = $this->http()->post(
            self::GRAPH_BASE.'/drives/'.$driveId.'/items/'.$itemId.'/invite',
            [
                'recipients' => [
                    ['email' => $email],
                ],
                'message' => $message,
                'requireSignIn' => true,
                'sendInvitation' => true,
                'roles' => ['read'],
            ],
        );

        if (! $response->successful()) {
            throw new RuntimeException($this->errorMessage(
                $response->json(),
                $response->status(),
                'SharePoint invitation was not sent.',
            ));
        }
    }

    public function ensureFolderPath(string $driveId, string $folderPath): void
    {
        $folderPath = $this->normalizePath($folderPath);
        if ($folderPath === '') {
            return;
        }

        $currentPath = '';
        $parentId = 'root';

        foreach (explode('/', $folderPath) as $segment) {
            if ($segment === '') {
                continue;
            }

            $currentPath = $currentPath === '' ? $segment : $currentPath.'/'.$segment;
            $encoded = $this->encodePath($currentPath);
            $existing = $this->http()->get(self::GRAPH_BASE.'/drives/'.$driveId.'/root:/'.$encoded);

            if ($existing->successful() && filled($existing->json('id'))) {
                $parentId = (string) $existing->json('id');

                continue;
            }

            $parentId = $this->createChildFolder($driveId, $parentId, $segment);
        }
    }

    protected function createChildFolder(string $driveId, string $parentId, string $name): string
    {
        $childrenUrl = $parentId === 'root'
            ? self::GRAPH_BASE.'/drives/'.$driveId.'/root/children'
            : self::GRAPH_BASE.'/drives/'.$driveId.'/items/'.$parentId.'/children';

        $create = $this->http()->post($childrenUrl, [
            'name' => $name,
            'folder' => new \stdClass,
            '@microsoft.graph.conflictBehavior' => 'fail',
        ]);

        if ($create->successful() && filled($create->json('id'))) {
            return (string) $create->json('id');
        }

        // Already exists (race) or filter-less fallback: resolve by path from parent listing.
        if ($create->status() === 409 || $create->status() === 400) {
            $list = $this->http()->get($childrenUrl, [
                '$select' => 'id,name,folder',
                '$top' => 200,
            ]);

            foreach ($list->json('value') ?? [] as $item) {
                if (($item['name'] ?? null) === $name && isset($item['id'])) {
                    return (string) $item['id'];
                }
            }
        }

        throw new RuntimeException($this->errorMessage($create->json(), $create->status(), 'Could not create SharePoint folder "'.$name.'".'));
    }

    public function resolveDriveId(): string
    {
        if (filled($this->settings->drive_id)) {
            return (string) $this->settings->drive_id;
        }

        $siteId = $this->resolveSiteId();

        if (filled($this->settings->document_library)) {
            $library = (string) $this->settings->document_library;
            $drives = $this->http()->get(self::GRAPH_BASE.'/sites/'.$siteId.'/drives');

            if (! $drives->successful()) {
                throw new RuntimeException($this->errorMessage($drives->json(), $drives->status(), 'Could not list SharePoint drives.'));
            }

            foreach ($drives->json('value') ?? [] as $drive) {
                if (strcasecmp((string) ($drive['name'] ?? ''), $library) === 0 && filled($drive['id'] ?? null)) {
                    return (string) $drive['id'];
                }
            }

            throw new RuntimeException('SharePoint document library "'.$library.'" was not found on the site.');
        }

        $drive = $this->http()->get(self::GRAPH_BASE.'/sites/'.$siteId.'/drive');
        if (! $drive->successful() || blank($drive->json('id'))) {
            throw new RuntimeException($this->errorMessage($drive->json(), $drive->status(), 'Could not resolve default SharePoint drive.'));
        }

        return (string) $drive->json('id');
    }

    public function resolveSiteId(): string
    {
        if (filled($this->settings->site_id)) {
            return (string) $this->settings->site_id;
        }

        $siteUrl = rtrim((string) $this->settings->site_url, '/');
        if ($siteUrl === '') {
            throw new RuntimeException('SharePoint site URL or site ID is required.');
        }

        $parts = parse_url($siteUrl);
        $host = (string) ($parts['host'] ?? '');
        $path = (string) ($parts['path'] ?? '');

        if ($host === '') {
            throw new RuntimeException('SharePoint site URL is invalid.');
        }

        $path = $path === '' || $path === '/' ? '' : $path;
        $url = $path === ''
            ? self::GRAPH_BASE.'/sites/'.$host
            : self::GRAPH_BASE.'/sites/'.$host.':'.$path;

        $response = $this->http()->get($url);
        if (! $response->successful() || blank($response->json('id'))) {
            throw new RuntimeException($this->errorMessage($response->json(), $response->status(), 'Could not resolve SharePoint site.'));
        }

        return (string) $response->json('id');
    }

    public function accessToken(): string
    {
        $tenant = trim((string) $this->settings->tenant_id);
        $clientId = trim((string) $this->settings->client_id);
        $clientSecret = (string) $this->settings->client_secret;

        if ($tenant === '' || $clientId === '' || $clientSecret === '') {
            throw new RuntimeException('SharePoint credentials are incomplete. Set them under System ? Integrations ? SharePoint.');
        }

        $cacheKey = 'sharepoint.graph.token.'.hash('sha256', $tenant.'|'.$clientId);

        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = Http::asForm()->post(
            'https://login.microsoftonline.com/'.$tenant.'/oauth2/v2.0/token',
            [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'scope' => 'https://graph.microsoft.com/.default',
                'grant_type' => 'client_credentials',
            ],
        );

        if (! $response->successful() || blank($response->json('access_token'))) {
            throw new RuntimeException($this->errorMessage($response->json(), $response->status(), 'SharePoint authentication failed.'));
        }

        $token = (string) $response->json('access_token');
        $expiresIn = max(60, (int) ($response->json('expires_in') ?? 3600) - 120);
        Cache::put($cacheKey, $token, $expiresIn);

        return $token;
    }

    protected function http(): PendingRequest
    {
        return Http::withToken($this->accessToken())
            ->acceptJson()
            ->timeout(120);
    }

    public function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $path = trim($path, "/ \t\n\r\0\x0B");
        $segments = array_values(array_filter(
            explode('/', $path),
            fn (string $segment): bool => $segment !== '' && $segment !== '.',
        ));

        return implode('/', array_map(fn (string $segment): string => $this->sanitizeFolderName($segment), $segments));
    }

    public function sanitizeFolderName(string $name): string
    {
        $name = trim($name);
        $name = preg_replace('/[\\\\\/:\*\?"<>\|]+/u', '-', $name) ?? $name;
        $name = trim($name, ' .');

        return $name !== '' ? $name : 'Untitled';
    }

    public function sanitizeFileName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\\\\\/:\*\?"<>\|]+/u', '-', $name) ?? $name;
        $name = trim($name);

        return $name !== '' ? $name : 'document.bin';
    }

    protected function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    protected function errorMessage(?array $payload, int $status, string $fallback): string
    {
        $message = $payload['error']['message']
            ?? $payload['error_description']
            ?? $payload['message']
            ?? null;

        if (is_string($message) && $message !== '') {
            return $fallback.' '.$message.' (HTTP '.$status.')';
        }

        return $fallback.' (HTTP '.$status.')';
    }
}

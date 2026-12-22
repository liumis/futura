<?php

namespace App\Services;

use App\Enums\ActivityLogEvent;
use App\Models\ActivityLog;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class ActivityLogger
{
    /** Retention period for activity logs. */
    public const RETENTION_YEARS = 3;

    /**
     * @var list<string>
     */
    protected const SENSITIVE_ATTRIBUTES = [
        'password',
        'password_confirmation',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'api_token',
        'token',
        'file_content',
        'pdf_content',
    ];

    public static function log(
        ActivityLogEvent|string $event,
        string $description,
        ?Model $subject = null,
        array $properties = [],
        ?Request $request = null,
        ?int $userId = null,
        bool $allowWithoutUser = false,
    ): void {
        $resolvedUserId = $userId ?? auth()->id();

        if ($resolvedUserId === null && ! $allowWithoutUser) {
            return;
        }

        $request ??= request();
        $properties = self::withImpersonator($properties);

        $eventKey = $event instanceof ActivityLogEvent ? $event->value : $event;

        ActivityLog::query()->create([
            'user_id' => $resolvedUserId,
            'event_key' => $eventKey,
            'subject_type' => $subject ? $subject->getMorphClass() : null,
            'subject_id' => $subject?->getKey(),
            'description' => $description,
            'properties' => $properties === [] ? null : $properties,
            'ip_address' => $request?->ip(),
            'user_agent' => filled($request?->userAgent())
                ? substr((string) $request->userAgent(), 0, 1000)
                : null,
        ]);
    }

    /**
     * Log Eloquent create / update / delete for any auditable model.
     */
    public static function logModelEvent(Model $model, string $action): void
    {
        $base = Str::snake(class_basename($model));
        $eventKey = $base.'.'.$action;
        $label = Str::headline(class_basename($model));
        $id = $model->getKey();

        $properties = [];

        if ($action === 'created') {
            $properties['attributes'] = self::safeAttributes($model->getAttributes());
        } elseif ($action === 'updated') {
            $changes = self::safeAttributes($model->getChanges());
            unset($changes['updated_at']);

            if ($changes === []) {
                return;
            }

            $properties['changes'] = $changes;
        } elseif ($action === 'deleted') {
            $properties['deleted_id'] = $id;
            $properties['attributes'] = self::safeAttributes($model->getAttributes());
        }

        $description = match ($action) {
            'created' => "{$label} #{$id} created",
            'updated' => "{$label} #{$id} updated",
            'deleted' => "{$label} #{$id} deleted",
            default => "{$label} #{$id} {$action}",
        };

        self::log(
            $eventKey,
            $description,
            $action === 'deleted' ? null : $model,
            $properties,
        );
    }

    /**
     * Log report / export / file generation.
     *
     * @param  array<string, mixed>  $properties
     */
    public static function logReportGenerated(
        string $reportName,
        string $format,
        ?Model $subject = null,
        array $properties = [],
    ): void {
        self::log(
            ActivityLogEvent::ReportGenerated,
            'Report generated: '.$reportName.' ('.$format.')',
            $subject,
            array_merge([
                'report' => $reportName,
                'format' => $format,
                'action' => 'generated',
            ], $properties),
        );
    }

    /**
     * Log report / export / file download or inline view.
     *
     * @param  array<string, mixed>  $properties
     */
    public static function logReportDownloaded(
        string $reportName,
        string $format,
        ?Model $subject = null,
        array $properties = [],
    ): void {
        self::log(
            ActivityLogEvent::ReportDownloaded,
            'Report downloaded: '.$reportName.' ('.$format.')',
            $subject,
            array_merge([
                'report' => $reportName,
                'format' => $format,
                'action' => 'downloaded',
            ], $properties),
        );
    }

    /**
     * Log a user file upload (SharePoint or local ingest).
     *
     * @param  array<string, mixed>  $properties
     */
    public static function logFileUploaded(
        string $fileLabel,
        string $format,
        ?Model $subject = null,
        array $properties = [],
    ): void {
        self::log(
            ActivityLogEvent::FileUploaded,
            'File uploaded: '.$fileLabel.' ('.$format.')',
            $subject,
            array_merge([
                'file' => $fileLabel,
                'format' => $format,
                'action' => 'uploaded',
            ], $properties),
        );
    }

    /**
     * Log opening or viewing a stored file (app proxy or SharePoint redirect).
     *
     * @param  array<string, mixed>  $properties
     */
    public static function logFileOpened(
        string $fileLabel,
        string $format,
        ?Model $subject = null,
        array $properties = [],
    ): void {
        self::log(
            ActivityLogEvent::FileOpened,
            'File opened: '.$fileLabel.' ('.$format.')',
            $subject,
            array_merge([
                'file' => $fileLabel,
                'format' => $format,
                'action' => 'opened',
            ], $properties),
        );
    }

    /**
     * Login events: authenticated user, no auth()->id() guard issues — use listener.
     */
    public static function logLogin(Model $user, ?Request $request = null): void
    {
        $request ??= request();
        $panel = self::failedLoginPanel($request);

        ActivityLog::query()->create([
            'user_id' => $user->getKey(),
            'event_key' => ActivityLogEvent::AuthLogin->value,
            'subject_type' => $user->getMorphClass(),
            'subject_id' => $user->getKey(),
            'description' => 'User logged in: '.$user->email,
            'properties' => [
                'panel' => $panel,
            ],
            'ip_address' => $request?->ip(),
            'user_agent' => filled($request?->userAgent())
                ? substr((string) $request->userAgent(), 0, 1000)
                : null,
        ]);
    }

    /**
     * Failed login events: can happen without authenticated session.
     *
     * @param  array<string, mixed>  $credentials
     */
    public static function logFailedLogin(?Model $user, array $credentials = [], ?Request $request = null): void
    {
        $request ??= request();

        $identifier = (string) ($credentials['email'] ?? $credentials['name'] ?? $credentials['login'] ?? 'unknown');
        $panel = self::failedLoginPanel($request);
        $account = $user instanceof User
            ? $user
            : User::withTrashed()->where('email', $identifier)->first();
        $reason = self::failedLoginReason($account, $credentials, $panel);

        ActivityLog::query()->create([
            'user_id' => $account?->getKey() ?? $user?->getKey(),
            'event_key' => ActivityLogEvent::AuthLoginFailed->value,
            'subject_type' => ($account ?? $user)?->getMorphClass(),
            'subject_id' => ($account ?? $user)?->getKey(),
            'description' => 'Failed '.$panel.' login: '.$identifier.' ('.$reason.')',
            'properties' => [
                'identifier' => $identifier,
                'panel' => $panel,
                'reason' => $reason,
            ],
            'ip_address' => $request?->ip(),
            'user_agent' => filled($request?->userAgent())
                ? substr((string) $request->userAgent(), 0, 1000)
                : null,
        ]);
    }

    private static function failedLoginPanel(?Request $request): string
    {
        $panelId = Filament::getCurrentPanel()?->getId();
        if ($panelId === 'customer') {
            return 'customer';
        }
        if ($panelId === 'admin') {
            return 'internal';
        }

        $host = strtolower((string) $request?->getHost());
        if (str_starts_with($host, 'customers.')) {
            return 'customer';
        }

        $path = trim((string) $request?->path(), '/');
        if ($path === 'customer' || str_starts_with($path, 'customer/')) {
            return 'customer';
        }

        return 'internal';
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private static function failedLoginReason(?User $user, array $credentials, string $panel): string
    {
        if (! $user instanceof User) {
            return 'email not found';
        }

        if ($user->trashed()) {
            return 'account deleted';
        }

        $password = (string) ($credentials['password'] ?? '');
        if ($password === '' || ! Hash::check($password, (string) $user->getAuthPassword())) {
            return 'wrong password';
        }

        if (! $user->isActive()) {
            return 'account inactive';
        }

        $panelId = $panel === 'customer' ? 'customer' : 'admin';
        $filamentPanel = Filament::getPanel($panelId);
        if (! $user->canAccessPanel($filamentPanel)) {
            if ($panel === 'internal' && $user->hasRole(User::ROLE_CUSTOMER)) {
                return 'customer account cannot open internal';
            }

            if ($panel === 'customer') {
                return 'account cannot open customer login';
            }

            return 'account cannot open internal';
        }

        return 'login rejected';
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    protected static function withImpersonator(array $properties): array
    {
        if (array_key_exists('impersonator_id', $properties)) {
            return $properties;
        }

        $impersonator = Impersonation::impersonator();

        if (! $impersonator instanceof User) {
            return $properties;
        }

        $properties['impersonator_id'] = (int) $impersonator->getKey();
        $properties['impersonator_name'] = $impersonator->displayName();
        $properties['impersonator_email'] = $impersonator->email;

        return $properties;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected static function safeAttributes(array $attributes): array
    {
        foreach (self::SENSITIVE_ATTRIBUTES as $key) {
            unset($attributes[$key]);
        }

        foreach ($attributes as $key => $value) {
            if (is_string($value) && strlen($value) > 2000) {
                $attributes[$key] = '[omitted: '.strlen($value).' bytes]';
            }
        }

        return $attributes;
    }
}

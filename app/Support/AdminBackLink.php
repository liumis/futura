<?php

namespace App\Support;

use App\Models\User;
use App\Services\AdminHomepage;
use Filament\Resources\Pages\ManageRelatedRecords;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Mechanisms\HandleComponents\HandleComponents;

/**
 * Back target for any admin page: where the user came from, the parent breadcrumb,
 * or their homepage when there is nowhere else to go.
 */
final class AdminBackLink
{
    /** @var array{url: string, label: string}|null */
    private static ?array $stashed = null;

    private static ?int $requestId = null;

    /**
     * Called from the page body, while that Livewire page is still on the stack.
     * The topbar renders later, outside the page, and reads the stash.
     */
    public static function capture(): void
    {
        self::$requestId = spl_object_id(request());
        self::$stashed = self::resolve();
    }

    /**
     * @return array{url: string, label: string}|null
     */
    public static function current(): ?array
    {
        if (self::$requestId !== spl_object_id(request())) {
            return null;
        }

        return self::$stashed;
    }

    /**
     * @return array{url: string, label: string}|null
     */
    public static function resolve(): ?array
    {
        $page = self::pageComponent();
        $current = url()->current();
        $breadcrumbs = [];

        if ($page !== null && method_exists($page, 'getBreadcrumbs')) {
            $crumbs = $page->getBreadcrumbs();
            $breadcrumbs = is_array($crumbs) ? $crumbs : [];
        }

        $parent = $breadcrumbs !== [] ? self::fromBreadcrumbs($breadcrumbs, $current) : null;

        $previous = null;
        if ($page !== null && property_exists($page, 'previousUrl') && is_string($page->previousUrl)) {
            $previous = self::safeUrl($page->previousUrl, $current);
        }

        if ($previous === null) {
            $previous = self::safeUrl((string) url()->previous(), $current);
        }

        if ($previous !== null) {
            return [
                'url' => $previous,
                'label' => self::labelFor($breadcrumbs, $previous)
                    ?? (($parent !== null && $parent['url'] === $previous) ? $parent['label'] : '')
                    ?? '',
            ];
        }

        $related = $page !== null ? self::relatedRecordUrl($page, $current) : null;
        if ($related !== null) {
            return $related;
        }

        if ($parent !== null) {
            return $parent;
        }

        return self::homepage($current);
    }

    /**
     * Last breadcrumb URL that is not the current page.
     *
     * @param  array<int|string, mixed>  $breadcrumbs
     * @return array{url: string, label: string}|null
     */
    public static function fromBreadcrumbs(array $breadcrumbs, string $currentUrl): ?array
    {
        $parent = null;

        foreach ($breadcrumbs as $key => $label) {
            if (! is_string($key)) {
                continue;
            }

            $url = self::safeUrl($key, $currentUrl);
            if ($url === null) {
                continue;
            }

            $parent = [
                'url' => $url,
                'label' => self::labelText($label),
            ];
        }

        return $parent;
    }

    /**
     * @return array{url: string, label: string}|null
     */
    private static function homepage(string $currentUrl): ?array
    {
        $user = auth()->user();
        $home = AdminHomepage::urlFor($user instanceof User ? $user : null);
        $url = self::safeUrl($home, $currentUrl);

        if ($url === null) {
            return null;
        }

        return [
            'url' => $url,
            'label' => 'Home',
        ];
    }

    /**
     * @return array{url: string, label: string}|null
     */
    private static function relatedRecordUrl(object $page, string $currentUrl): ?array
    {
        if (! $page instanceof ManageRelatedRecords) {
            return null;
        }

        $resource = $page::getResource();
        $record = $page->getRecord();
        $pageName = match (true) {
            $resource::hasPage('edit') && $resource::canEdit($record) => 'edit',
            $resource::hasPage('view') && $resource::canView($record) => 'view',
            default => null,
        };

        if ($pageName === null) {
            return null;
        }

        $url = self::safeUrl($resource::getUrl($pageName, ['record' => $record]), $currentUrl);
        if ($url === null) {
            return null;
        }

        $label = $resource::hasRecordTitle()
            ? self::labelText($resource::getRecordTitle($record))
            : '';

        return [
            'url' => $url,
            'label' => $label,
        ];
    }

    private static function pageComponent(): ?object
    {
        foreach (array_reverse(HandleComponents::$componentStack) as $component) {
            if (is_object($component) && method_exists($component, 'getBreadcrumbs')) {
                return $component;
            }
        }

        return null;
    }

    /**
     * @param  array<int|string, mixed>  $breadcrumbs
     */
    private static function labelFor(array $breadcrumbs, string $url): ?string
    {
        $path = self::path($url);

        foreach ($breadcrumbs as $key => $label) {
            if (! is_string($key) || self::path($key) !== $path) {
                continue;
            }

            $text = self::labelText($label);

            return $text !== '' ? $text : null;
        }

        return null;
    }

    private static function labelText(mixed $label): string
    {
        if ($label instanceof Htmlable) {
            return trim(strip_tags($label->toHtml()));
        }

        return is_scalar($label) ? trim((string) $label) : '';
    }

    private static function safeUrl(string $url, string $currentUrl): ?string
    {
        $url = trim($url);
        if ($url === '' || (! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://'))) {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);
        $allowedHosts = array_filter([
            request()->getHost(),
            parse_url((string) config('app.url'), PHP_URL_HOST),
        ]);
        $allowedHosts = array_map(strtolower(...), array_map(strval(...), $allowedHosts));
        if (is_string($host) && ! in_array(strtolower($host), $allowedHosts, true)) {
            return null;
        }

        $path = self::path($url);
        if ($path === self::path($currentUrl)) {
            return null;
        }

        if (str_contains($path, '/login') || str_contains($path, '/logout')) {
            return null;
        }

        return $url;
    }

    private static function path(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        return rtrim(is_string($path) ? $path : '', '/') ?: '/';
    }
}

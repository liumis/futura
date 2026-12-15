<?php

namespace App\Services;

use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Models\Collection;
use App\Models\SharepointSetting;
use App\Models\User;
use App\Notifications\SharepointAccessRequestNotification;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Product documents live in one SharePoint catalog folder. A new customer gets
 * a read invitation by email; the in-app page still filters which collections they see.
 */
final class SharepointCollectionCatalog
{
    public static function folderPath(?SharepointSetting $settings = null): string
    {
        $settings ??= SharepointSetting::instance();
        $client = SharepointGraphClient::make($settings);
        $segments = [];

        if (filled($settings->root_folder_path)) {
            $root = $client->normalizePath((string) $settings->root_folder_path);
            if ($root !== '') {
                $segments[] = $root;
            }
        }

        $segments[] = 'collections';

        return implode('/', $segments);
    }

    public static function invite(User $customer, bool $force = false): bool
    {
        if (! $force && $customer->collection_catalog_invited_at !== null) {
            return false;
        }

        $sent = self::send(
            $customer,
            self::folderPath(),
            'You can read the Futura product documents catalog.',
        );

        if ($sent) {
            $customer->forceFill(['collection_catalog_invited_at' => now()])->save();
        }

        return $sent;
    }

    public static function inviteToCollection(User $customer, Collection $collection): bool
    {
        $name = filled($collection->name) ? (string) $collection->name : 'this collection';

        return self::send(
            $customer,
            SharepointCollectionUploader::folderPathForCollection($collection),
            'You can read the Futura product documents for '.$name.'.',
        );
    }

    /**
     * Customer asks staff to email a SharePoint invitation. Portal download links stay unchanged.
     */
    public static function requestAccess(User $customer): int
    {
        if (! $customer->hasRole(User::ROLE_CUSTOMER)) {
            return 0;
        }

        $label = self::customerLabel($customer);
        $url = CustomerResource::getUrl('edit', ['record' => $customer], panel: 'admin');
        $notification = new SharepointAccessRequestNotification($label, $url, (int) $customer->getKey());
        $sent = 0;

        foreach (User::query()->role(User::ROLE_ADMIN)->get() as $admin) {
            $admin->notify($notification);
            $sent++;
        }

        return $sent;
    }

    private static function send(User $customer, string $folderPath, string $message): bool
    {
        if (! $customer->hasRole(User::ROLE_CUSTOMER)) {
            return false;
        }

        $email = trim((string) $customer->email);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            Notification::make()
                ->title('SharePoint invitation was not sent')
                ->body('This customer has no email address.')
                ->warning()
                ->send();

            return false;
        }

        $settings = SharepointSetting::instance();
        if (! $settings->isReady()) {
            Notification::make()
                ->title('SharePoint invitation was not sent')
                ->body('SharePoint is not configured.')
                ->warning()
                ->send();

            return false;
        }

        try {
            $client = SharepointGraphClient::make($settings);
            $folder = $client->folderItem($folderPath);
            $client->inviteReader($folder['id'], $email, $message);
        } catch (Throwable $exception) {
            Log::warning('SharePoint product catalog invitation failed.', [
                'user_id' => $customer->getKey(),
                'email' => $email,
                'folder' => $folderPath,
                'message' => $exception->getMessage(),
            ]);

            Notification::make()
                ->title('SharePoint invitation was not sent')
                ->body($exception->getMessage())
                ->warning()
                ->send();

            return false;
        }

        return true;
    }

    private static function customerLabel(User $customer): string
    {
        $company = trim((string) ($customer->company_name ?? ''));
        if ($company !== '') {
            return $company;
        }

        $name = trim(implode(' ', array_filter([$customer->name, $customer->surname])));

        return $name !== '' ? $name : (string) $customer->email;
    }
}

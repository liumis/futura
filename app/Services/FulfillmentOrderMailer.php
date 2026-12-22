<?php

namespace App\Services;

use App\Enums\SystemEmailType;
use App\Models\CustomerShippingAddress;
use App\Models\MailTemplate;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ShippingSetting;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

class FulfillmentOrderMailer
{
    public static function settings(): ShippingSetting
    {
        return ShippingSetting::defaultProvider();
    }

    /**
     * @param  array<string|int, int>  $amounts
     */
    public static function preview(Order $order, array $amounts = [], ?User $customer = null): string
    {
        $order->loadMissing(['orderItems.product.color.collection', 'user']);
        $customer ??= $order->user;

        if ($amounts === []) {
            $amounts = $order->orderItems
                ->filter(fn ($item): bool => (int) $item->amount > 0)
                ->mapWithKeys(fn ($item): array => [(int) $item->product_id => (int) $item->amount])
                ->all();
        }

        $notes = self::notesFromOrder($order);
        $stats = OrderPackageCalculator::calculate($order);

        return self::withCustomerCourierNote(self::buildBody(
            $order->id,
            $amounts,
            $customer,
            $stats['palletes'] > 0 ? $stats['palletes'] : null,
            filled($order->warehouse_comment) ? (string) $order->warehouse_comment : null,
            $notes,
        ), $order);
    }

    public static function withCustomerCourierNote(string $body, Order $order): string
    {
        if (! $order->usesCustomerCourier()) {
            return $body;
        }

        $note = $order->hasCourierLabel()
            ? 'Customer courier: the customer will collect with their own courier. The shipping label is attached.'
            : 'Customer courier: the customer will collect with their own courier. The shipping label is not uploaded yet.';

        if (str_contains($body, $note)) {
            return $body;
        }

        return trim($body)."\n\n".$note;
    }

    /**
     * @param  array<string|int, int>  $amounts
     * @param  list<string>|null  $toEmails  null = shipping settings warehouse email
     * @param  list<string>|null  $ccEmails  null = shipping settings fulfillment CC
     */
    public static function send(
        Order $order,
        ?string $body = null,
        array $amounts = [],
        ?array $toEmails = null,
        ?array $ccEmails = null,
        ?string $subject = null,
    ): void {
        $settings = self::settings();
        $to = $toEmails !== null ? self::normalizeEmails($toEmails) : self::defaultToEmails();
        $cc = $ccEmails !== null ? self::normalizeEmails($ccEmails) : self::defaultCcEmails();

        if ($to === []) {
            throw new \RuntimeException('Fulfillment warehouse email is not set. Add at least one To address, or configure it on Shipping settings.');
        }

        $order->loadMissing(['orderItems.product.color.collection', 'user', 'package']);

        if ($amounts === []) {
            $amounts = $order->orderItems
                ->filter(fn ($item): bool => (int) $item->amount > 0)
                ->mapWithKeys(fn ($item): array => [(int) $item->product_id => (int) $item->amount])
                ->all();
        }

        $notes = self::notesFromOrder($order);
        $stats = OrderPackageCalculator::calculate($order);
        $body = filled($body) ? trim($body) : self::buildBody(
            $order->id,
            $amounts,
            $order->user,
            $stats['palletes'] > 0 ? $stats['palletes'] : null,
            filled($order->warehouse_comment) ? (string) $order->warehouse_comment : null,
            $notes,
        );
        $body = self::finalizeBodyForOrder($body, $order->id);
        $body = self::withCustomerCourierNote($body, $order);
        $customer = $order->user instanceof User ? $order->user : null;
        $resolvedSubject = filled($subject)
            ? trim((string) $subject)
            : self::defaultSubject($order->id, $customer);

        if ($resolvedSubject === '') {
            $resolvedSubject = self::defaultSubject($order->id, $customer);
        }

        $resolvedSubject = str_replace(
            ['(new)', '#0', '{order_id}'],
            self::orderReference($order->id),
            $resolvedSubject,
        );

        SystemMail::ensureCanSend(SystemEmailType::FulfillmentOrder);

        // Avoid duplicating an address in both To and CC.
        $cc = array_values(array_filter(
            $cc,
            static fn (string $email): bool => ! in_array($email, $to, true),
        ));

        $labelContents = null;
        $labelFilename = null;

        if ($order->usesCustomerCourier()) {
            $labelContents = $order->courierLabelContents();
            $labelFilename = $order->courierLabelFilename();

            if ($labelContents === null) {
                throw new \RuntimeException('Customer courier label is missing. Upload the attachment before emailing DSV.');
            }
        }

        Mail::raw($body, function ($message) use ($settings, $to, $cc, $resolvedSubject, $customer, $labelContents, $labelFilename): void {
            $message->to($to);

            if ($cc !== []) {
                $message->cc($cc);
            }

            self::applyFrom($message, $settings, $customer);
            $message->subject($resolvedSubject);

            if (is_string($labelContents) && is_string($labelFilename)) {
                $message->attachData($labelContents, $labelFilename);
            }
        });

        Order::query()
            ->whereKey($order->id)
            ->update([
                'warehouse_email_sent_at' => now(),
                'warehouse_email_sent_to' => implode(', ', $to),
                'warehouse_email_sent_cc' => $cc !== [] ? implode(', ', $cc) : null,
            ]);
    }

    public static function defaultSubject(int $orderId, ?User $customer = null): string
    {
        $template = self::fulfillmentTemplateForCustomer($customer);
        $base = $template instanceof MailTemplate
            ? trim((string) ($template->subject ?? ''))
            : '';
        if ($base === '') {
            $base = 'Order';
        } else {
            // Order id is always appended at the end — strip placeholder from the template base.
            $base = str_replace('{order_id}', '', $base);
            $base = trim(preg_replace('/\s{2,}/', ' ', $base) ?? $base);
            $base = trim($base, " \t-–|");
            if ($base === '') {
                $base = 'Order';
            }
        }

        $parts = [$base];
        $name = self::customerDisplayName($customer);
        if ($name !== '') {
            $parts[] = $name;
        }
        $parts[] = self::orderReference($orderId);

        return implode(' | ', $parts);
    }

    public static function fulfillmentTemplateForCustomer(?User $customer): ?MailTemplate
    {
        $settings = self::settings();

        if ($customer instanceof User && $customer->hasNoShipping()) {
            $noShipping = $settings->fulfillmentMailTemplateNoShipping;
            if ($noShipping instanceof MailTemplate) {
                return $noShipping;
            }
        }

        $default = $settings->fulfillmentMailTemplate;

        return $default instanceof MailTemplate ? $default : null;
    }

    public static function customerDisplayName(?User $customer): string
    {
        if ($customer === null) {
            return '';
        }

        $name = trim((string) ($customer->company_name ?? ''));
        if ($name === '') {
            $name = trim(implode(' ', array_filter([$customer->name, $customer->surname])));
        }

        return $name;
    }

    /**
     * @return list<string>
     */
    public static function defaultToEmails(): array
    {
        return self::normalizeEmails([
            trim((string) (self::settings()->fulfillment_warehouse_email ?? '')),
        ]);
    }

    /**
     * @return list<string>
     */
    public static function defaultCcEmails(): array
    {
        return self::ccAddresses(self::settings());
    }

    /**
     * @param  list<string>|string|null  $value
     * @return list<string>
     */
    public static function normalizeEmails(array|string|null $value): array
    {
        if ($value === null) {
            return [];
        }

        $parts = is_array($value)
            ? $value
            : (preg_split('/[,;\\s]+/', (string) $value) ?: []);

        $emails = [];

        foreach ($parts as $part) {
            $email = strtolower(trim((string) $part));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $emails[] = $email;
            }
        }

        return array_values(array_unique($emails));
    }

    /**
     * @param  array<string|int, int>  $amounts
     * @param  array<string|int, string|null>  $notes
     */
    public static function buildBody(
        int $orderId,
        array $amounts,
        ?User $customer = null,
        ?int $palletCount = null,
        ?string $warehouseComment = null,
        array $notes = [],
    ): string {
        $template = self::fulfillmentTemplateForCustomer($customer);
        $templateText = trim((string) ($template?->text ?? ''));
        $customerBlock = self::formatCustomerBlock($customer);
        $itemsList = WarehouseOrderMailer::formatItemsList($amounts, $notes);
        $rollCount = 0;
        foreach ($amounts as $qty) {
            $qty = (int) $qty;
            if ($qty > 0) {
                $rollCount += $qty;
            }
        }
        $palletBlock = ($palletCount !== null && $palletCount > 0)
            ? OrderPackageCalculator::formatPalletStackLines($rollCount, $palletCount)
            : null;
        $comment = trim((string) ($warehouseComment ?? ''));
        $commentBlock = $comment !== ''
            ? "Warehouse comment:\n".$comment
            : null;

        $parts = array_values(array_filter([
            str_replace('{order_id}', self::orderReference($orderId), $templateText),
            $customerBlock,
            $itemsList,
            $palletBlock,
            $commentBlock,
        ], fn (?string $part): bool => filled($part) && trim((string) $part) !== ''));

        if ($parts === []) {
            return 'Order #'.self::orderReference($orderId);
        }

        return implode("\n\n", $parts);
    }

    /**
     * @return array<int, string>
     */
    public static function notesFromOrder(Order $order): array
    {
        $order->loadMissing('orderItems');

        $notes = [];

        foreach ($order->orderItems as $item) {
            if (! $item instanceof OrderItem) {
                continue;
            }

            if ((int) $item->amount <= 0) {
                continue;
            }

            $notes[(int) $item->product_id] = trim((string) ($item->notes ?? ''));
        }

        return $notes;
    }

    /**
     * @param  array<string|int, mixed>  $notes
     * @return array<string|int, string>
     */
    public static function normalizeNotes(array $notes): array
    {
        $normalized = [];

        foreach ($notes as $productId => $note) {
            $normalized[$productId] = trim((string) ($note ?? ''));
        }

        return $normalized;
    }

    private static function orderReference(int $orderId): string
    {
        return $orderId > 0 ? (string) $orderId : '(new)';
    }

    private static function finalizeBodyForOrder(string $body, int $orderId): string
    {
        $reference = self::orderReference($orderId);

        return str_replace(['(new)', '#0', '{order_id}'], $reference, $body);
    }

    private static function applyFrom(mixed $message, ShippingSetting $settings, ?User $customer = null): void
    {
        $user = auth()->user() instanceof User ? auth()->user() : null;
        $template = self::fulfillmentTemplateForCustomer($customer) ?? $settings->fulfillmentMailTemplate;
        $templateFromName = trim((string) ($template instanceof MailTemplate ? $template->from_name : ''));
        $userName = '';

        if ($user instanceof User) {
            $userName = trim(implode(' ', array_filter([$user->name, $user->surname])));
            if ($userName === '') {
                $userName = trim((string) ($user->email ?? ''));
            }
        }

        $fromName = $templateFromName !== '' && $userName !== ''
            ? $templateFromName.' | '.$userName
            : ($templateFromName !== '' ? $templateFromName : null);

        SystemMail::applyFrom(
            $message,
            trim((string) ($settings->fulfillment_from_email ?? '')) ?: null,
            $fromName,
            $user,
        );
    }

    /**
     * @return list<string>
     */
    private static function ccAddresses(ShippingSetting $settings): array
    {
        return self::normalizeEmails((string) ($settings->fulfillment_cc_email ?? ''));
    }

    private static function formatCustomerBlock(?User $customer): string
    {
        if ($customer === null) {
            return '';
        }

        $customer->loadMissing('defaultShippingAddress');

        $name = self::customerDisplayName($customer);

        $defaultShipping = $customer->defaultShippingAddress instanceof CustomerShippingAddress
            ? $customer->defaultShippingAddress
            : null;

        $shipping = trim((string) (
            ($defaultShipping !== null ? $defaultShipping->address : null)
            ?? $customer->company_shipping_address
            ?? ''
        ));
        $email = trim((string) (
            ($defaultShipping !== null ? $defaultShipping->email : null)
            ?? $customer->email
            ?? ''
        ));
        $phone = trim((string) (
            ($defaultShipping !== null ? $defaultShipping->phone : null)
            ?? $customer->phone
            ?? ''
        ));

        $lines = ['Customer'];

        if ($name !== '') {
            $lines[] = $name;
        }

        if ($customer->hasNoShipping()) {
            $lines[] = 'No shipping — goods already on site / pickup (do not dispatch).';
        } elseif ($shipping !== '') {
            $lines[] = $shipping;
        }

        if ($email !== '') {
            $lines[] = $email;
        }

        if ($phone !== '') {
            $lines[] = $phone;
        }

        // Heading alone is not useful.
        if (count($lines) === 1) {
            return '';
        }

        return implode("\n", $lines);
    }
}

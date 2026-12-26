<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Services\OrderPackageCalculator;
use App\Services\PendingOrderAutoConfirm;
use App\Support\Money;
use Carbon\CarbonInterface;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'stock_reserved' => false,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'status',
        'stock_reserved',
        'amount',
        'shipping_cost',
        'tracking_number',
        'customer_order_number',
        'order_date',
        'submitted_at',
        'warehouse_email_sent_at',
        'warehouse_email_sent_to',
        'warehouse_email_sent_cc',
        'user_id',
        'reservation_id',
        'package_id',
        'pallet_count',
        'warehouse_comment',
        'customer_courier',
        'attachment',
        'attachment_name',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'stock_reserved' => 'boolean',
            'amount' => 'decimal:2',
            'shipping_cost' => 'decimal:2',
            'order_date' => 'date',
            'submitted_at' => 'datetime',
            'warehouse_email_sent_at' => 'datetime',
            'pallet_count' => 'integer',
            'customer_courier' => 'boolean',
        ];
    }

    public function usesCustomerCourier(): bool
    {
        return (bool) $this->customer_courier;
    }

    public function isCustomerEditable(): bool
    {
        $status = OrderStatus::fromMixed($this->status);

        if ($status === OrderStatus::Draft) {
            return true;
        }

        if ($status !== OrderStatus::Pending) {
            return false;
        }

        $expiresAt = $this->pendingEditExpiresAt();

        return $expiresAt !== null && $expiresAt->isFuture();
    }

    public function pendingSubmittedAt(): ?Carbon
    {
        if ($this->submitted_at instanceof Carbon) {
            return $this->submitted_at;
        }

        if (OrderStatus::fromMixed($this->status) !== OrderStatus::Pending) {
            return null;
        }

        return $this->created_at instanceof Carbon ? $this->created_at : null;
    }

    public function pendingEditExpiresAt(): ?Carbon
    {
        return $this->pendingSubmittedAt()?->copy()->addHours(PendingOrderAutoConfirm::EDIT_HOURS);
    }

    public function pendingEditTimeLeftLabel(): string
    {
        if (OrderStatus::fromMixed($this->status) !== OrderStatus::Pending) {
            return '—';
        }

        $expiresAt = $this->pendingEditExpiresAt();
        if ($expiresAt === null) {
            return '—';
        }

        $seconds = $expiresAt->getTimestamp() - now()->getTimestamp();
        if ($seconds <= 0) {
            return 'Expired';
        }

        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        if ($hours > 0 && $minutes > 0) {
            return $hours.' h '.$minutes.' min';
        }

        if ($hours > 0) {
            return $hours.' h';
        }

        if ($minutes > 0) {
            return $minutes.' min';
        }

        return '< 1 min';
    }

    public function pendingAutoConfirmAtLabel(): string
    {
        if (OrderStatus::fromMixed($this->status) !== OrderStatus::Pending) {
            return '—';
        }

        $expiresAt = $this->pendingEditExpiresAt();
        if ($expiresAt === null) {
            return '—';
        }

        return $expiresAt
            ->timezone((string) config('app.display_timezone', 'Europe/Vilnius'))
            ->format('Y-m-d H:i');
    }

    public function hasCourierLabel(): bool
    {
        return trim((string) ($this->attachment ?? '')) !== '';
    }

    public function courierLabelDisk(): string
    {
        return (string) config('filesystems.default', 'local');
    }

    public function courierLabelContents(): ?string
    {
        $path = trim((string) ($this->attachment ?? ''));

        if ($path === '' || ! Storage::disk($this->courierLabelDisk())->exists($path)) {
            return null;
        }

        $contents = Storage::disk($this->courierLabelDisk())->get($path);

        return is_string($contents) ? $contents : null;
    }

    public function courierLabelFilename(): string
    {
        $name = trim((string) ($this->attachment_name ?? ''));

        if ($name !== '') {
            return $name;
        }

        $path = trim((string) ($this->attachment ?? ''));

        return $path !== '' ? basename($path) : 'shipping-label.pdf';
    }

    public static function normalizeAttachmentPath(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = reset($value);
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' ? $value : null;
    }

    public function warehouseEmailSentTooltip(): ?string
    {
        $sentAt = $this->warehouse_email_sent_at;
        if (! $sentAt instanceof CarbonInterface) {
            return null;
        }

        $lines = [
            'Sent '.$sentAt->timezone((string) config('app.timezone'))->format('Y-m-d H:i'),
        ];

        $to = trim((string) ($this->warehouse_email_sent_to ?? ''));
        if ($to !== '') {
            $lines[] = 'To: '.$to;
        }

        $cc = trim((string) ($this->warehouse_email_sent_cc ?? ''));
        if ($cc !== '') {
            $lines[] = 'CC: '.$cc;
        }

        return implode("\n", $lines);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /**
     * Customer flagged No shipping — no DSV ship step; Ordered → Completed.
     */
    public function skipsShipping(): bool
    {
        $this->loadMissing('user');

        return $this->user instanceof User && $this->user->hasNoShipping();
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function itemCount(): int
    {
        $this->loadMissing('orderItems');

        return (int) $this->orderItems->sum('amount');
    }

    public function palletCount(): int
    {
        $this->loadMissing('orderItems');

        $amounts = $this->orderItems
            ->mapWithKeys(fn (OrderItem $item): array => [(int) $item->product_id => (int) $item->amount])
            ->all();

        $items = array_sum($amounts);
        if ($items <= 0) {
            return 0;
        }

        if (filled($this->pallet_count) && (int) $this->pallet_count > 0) {
            return (int) $this->pallet_count;
        }

        $packageId = filled($this->package_id)
            ? (int) $this->package_id
            : \App\Filament\Admin\Resources\Orders\OrderResource::packageIdFromAmounts($amounts);
        $package = filled($packageId) ? Package::query()->find($packageId) : null;
        $itemsOnPalette = OrderPackageCalculator::resolveItemsOnPalette($package);

        return max(1, (int) ceil($items / max(1, $itemsOnPalette)));
    }

    /**
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * @return Collection<int, Invoice>
     */
    public function invoiceCollection(): Collection
    {
        if ($this->relationLoaded('invoices')) {
            return $this->invoices;
        }

        return $this->invoices()->get();
    }

    /**
     * Latest sales invoice the customer may download. Generated on demand, never a SharePoint link.
     */
    public function customerInvoice(): ?Invoice
    {
        $invoice = $this->invoiceCollection()
            ->filter(fn (Invoice $row): bool => ! $row->is_own_account && $row->looksLikeSalesInvoice())
            ->sortByDesc(fn (Invoice $row): int => (int) $row->getKey())
            ->first();

        return $invoice instanceof Invoice ? $invoice : null;
    }

    /**
     * Aggregated invoice settlement for this order.
     *
     * @return 'paid'|'partly_paid'|'unpaid'|null null when the order has no invoice yet
     */
    public function paymentSettlementStatus(): ?string
    {
        $invoices = $this->invoiceCollection();

        if ($invoices->isEmpty()) {
            return null;
        }

        if ($invoices->every(fn (Invoice $invoice): bool => $invoice->isFullyPaid())) {
            return 'paid';
        }

        $hasProgress = $invoices->contains(
            fn (Invoice $invoice): bool => $invoice->isFullyPaid() || $invoice->isPartlyPaid()
        );

        if ($hasProgress) {
            return 'partly_paid';
        }

        return 'unpaid';
    }

    public function paymentSettlementLabel(): string
    {
        return match ($this->paymentSettlementStatus()) {
            'paid' => 'Paid',
            'partly_paid' => $this->partlyPaidSettlementLabel(),
            'unpaid' => 'Not paid',
            default => '—',
        };
    }

    public function paymentSettlementColor(): string
    {
        return match ($this->paymentSettlementStatus()) {
            'paid' => 'success',
            'partly_paid' => 'warning',
            'unpaid' => 'danger',
            default => 'gray',
        };
    }

    protected function partlyPaidSettlementLabel(): string
    {
        $invoices = $this->invoiceCollection();
        $paid = round($invoices->sum(fn (Invoice $invoice): float => (float) ($invoice->paid_amount ?? 0)), 2);
        $total = round($invoices->sum(fn (Invoice $invoice): float => (float) $invoice->sum_inc_vat), 2);
        $left = max(0, round($total - $paid, 2));

        return 'Partly paid · paid '.Money::format($paid).' · left '.Money::format($left);
    }
}

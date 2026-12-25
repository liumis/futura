<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Close historical gaps where a warehouse sales order and its FTE invoice
 * were imported as two orders, or where the invoice was left unlinked.
 */
class HistoricalOrderInvoiceReconciler
{
    public const DATE_WINDOW_DAYS = 7;

    /**
     * @return array{merged: int, relinked: int, linked_unlinked: int}
     */
    public function reconcile(): array
    {
        return DB::transaction(function (): array {
            $relinked = $this->relinkMisplacedInvoices();
            $merged = $this->mergeDuplicateHistoryOrders();
            $linked = $this->linkUnlinkedInvoices();

            return [
                'merged' => $merged,
                'relinked' => $relinked,
                'linked_unlinked' => $linked,
            ];
        });
    }

    /**
     * Existing sales order that should receive a newly imported invoice
     * instead of a second HIST|…|FTE order.
     *
     * @param  list<int>  $leatherProductIds
     */
    public function reusableOrderForInvoice(
        User $customer,
        string $invoiceDate,
        float $invoiceNet,
        array $leatherProductIds,
    ): ?Order {
        $orders = Order::query()
            ->with(['orderItems.product.productType', 'invoices'])
            ->where('user_id', $customer->id)
            ->where('name', 'like', HistoricalSalesOrderImporter::HISTORY_NAME_PREFIX.'%')
            ->whereDoesntHave('invoices', function ($query): void {
                $query->where('is_own_account', false);
            })
            ->get()
            ->filter(function (Order $order) use ($invoiceDate, $invoiceNet, $leatherProductIds): bool {
                if (! $this->withinWindow($order, $invoiceDate)) {
                    return false;
                }

                if ($this->amountsMatch((float) $order->amount, $invoiceNet)) {
                    return true;
                }

                $leather = $this->leatherQuantities($order);

                return $leather !== []
                    && $this->sameProductIds($leather, $this->idMap($leatherProductIds))
                    && $invoiceNet + 0.009 >= (float) $order->amount;
            })
            ->values();

        return $orders->count() === 1 ? $orders->first() : null;
    }

    public function attachInvoiceName(Order $order, string $invoiceNumber): void
    {
        $invoiceNumber = strtoupper(trim($invoiceNumber));
        $name = trim((string) $order->name);

        if ($invoiceNumber === '' || str_contains($name, '|'.$invoiceNumber)) {
            return;
        }

        if ($name === '' || ! str_starts_with($name, HistoricalSalesOrderImporter::HISTORY_NAME_PREFIX)) {
            return;
        }

        $order->forceFill([
            'name' => $name.'|'.$invoiceNumber,
        ])->save();
    }

    private function relinkMisplacedInvoices(): int
    {
        $moved = 0;

        foreach ($this->historyOrders() as $order) {
            $order->load('invoices');
            $invoice = $this->salesInvoice($order);
            if (! $invoice instanceof Invoice) {
                continue;
            }

            if ($this->amountsMatch((float) $order->amount, (float) $invoice->sum_without_vat)) {
                continue;
            }

            $invoiceDate = optional($invoice->invoice_date)?->toDateString();
            if ($invoiceDate === null) {
                continue;
            }

            $matches = $this->freshUninvoicedHistoryOrders()
                ->filter(function (Order $candidate) use ($order, $invoice, $invoiceDate): bool {
                    return (int) $candidate->user_id === (int) $order->user_id
                        && $this->withinWindow($candidate, $invoiceDate)
                        && $this->amountsMatch((float) $candidate->amount, (float) $invoice->sum_without_vat);
                })
                ->values();

            if ($matches->count() !== 1) {
                continue;
            }

            /** @var Order $target */
            $target = $matches->first();
            $this->moveInvoice($invoice, $target);
            $moved++;
        }

        return $moved;
    }

    private function mergeDuplicateHistoryOrders(): int
    {
        $merged = 0;
        $claimedInvoiceOrderIds = [];

        foreach ($this->freshUninvoicedHistoryOrders() as $salesOrder) {
            $candidates = $this->historyOrders()
                ->filter(function (Order $candidate) use ($salesOrder, $claimedInvoiceOrderIds): bool {
                    if ((int) $candidate->id === (int) $salesOrder->id) {
                        return false;
                    }
                    if (isset($claimedInvoiceOrderIds[(int) $candidate->id])) {
                        return false;
                    }
                    if ((int) $candidate->user_id !== (int) $salesOrder->user_id) {
                        return false;
                    }
                    if (! str_contains((string) $candidate->name, '|FTE')) {
                        return false;
                    }

                    $invoice = $this->salesInvoice($candidate);
                    if (! $invoice instanceof Invoice) {
                        return false;
                    }

                    $salesDate = optional($salesOrder->order_date)?->toDateString();
                    if ($salesDate === null || ! $this->withinWindow($candidate, $salesDate)) {
                        return false;
                    }

                    $salesLeather = $this->leatherQuantities($salesOrder);
                    $invoiceLeather = $this->leatherQuantities($candidate);
                    if ($salesLeather === [] || ! $this->sameProductIds($salesLeather, $invoiceLeather)) {
                        return false;
                    }

                    $invoiceNet = (float) $invoice->sum_without_vat;

                    return $this->amountsMatch((float) $salesOrder->amount, (float) $candidate->amount)
                        || $this->amountsMatch((float) $salesOrder->amount, $invoiceNet)
                        || $invoiceNet + 0.009 >= (float) $salesOrder->amount;
                })
                ->values();

            if ($candidates->count() !== 1) {
                continue;
            }

            /** @var Order $invoiceOrder */
            $invoiceOrder = $candidates->first();
            $invoice = $this->salesInvoice($invoiceOrder);
            if (! $invoice instanceof Invoice) {
                continue;
            }

            $this->absorbOrderLines($salesOrder, $invoiceOrder);
            $this->moveInvoice($invoice, $salesOrder);
            $invoiceOrder->orderItems()->delete();
            $invoiceOrder->delete();
            $claimedInvoiceOrderIds[(int) $invoiceOrder->id] = true;
            $merged++;
        }

        return $merged;
    }

    private function linkUnlinkedInvoices(): int
    {
        $linked = 0;

        $invoices = Invoice::query()
            ->whereNull('order_id')
            ->where('invoice_number', 'like', 'FTE%')
            ->where('is_own_account', false)
            ->where('sum_without_vat', '>', 0)
            ->orderBy('id')
            ->get();

        foreach ($invoices as $invoice) {
            $invoiceDate = optional($invoice->invoice_date)?->toDateString();
            if ($invoiceDate === null) {
                continue;
            }

            $matches = $this->freshUninvoicedHistoryOrders()
                ->filter(function (Order $order) use ($invoice, $invoiceDate): bool {
                    return $this->withinWindow($order, $invoiceDate)
                        && $this->amountsMatch((float) $order->amount, (float) $invoice->sum_without_vat);
                })
                ->values();

            if ($matches->count() !== 1) {
                continue;
            }

            /** @var Order $order */
            $order = $matches->first();
            $this->moveInvoice($invoice, $order);
            $linked++;
        }

        return $linked;
    }

    private function moveInvoice(Invoice $invoice, Order $order): void
    {
        $invoice->forceFill([
            'order_id' => null,
        ])->save();

        $order->loadMissing('user');
        $contactId = $order->user instanceof User
            ? Contact::syncFromCustomer($order->user)->id
            : $invoice->contact_id;

        $invoice->forceFill([
            'order_id' => $order->id,
            'contact_id' => $contactId,
        ])->save();

        $net = (float) $invoice->sum_without_vat;
        if ($net > 0) {
            $order->forceFill(['amount' => $net])->save();
        }

        $this->attachInvoiceName($order, (string) $invoice->invoice_number);
    }

    private function absorbOrderLines(Order $keeper, Order $source): void
    {
        $keeper->loadMissing('orderItems');
        $source->loadMissing('orderItems');

        $existing = $keeper->orderItems->keyBy(fn (OrderItem $item): int => (int) $item->product_id);

        foreach ($source->orderItems as $item) {
            $productId = (int) $item->product_id;
            $current = $existing->get($productId);

            if ($current instanceof OrderItem) {
                if ((int) $item->amount > (int) $current->amount) {
                    $current->forceFill(['amount' => (int) $item->amount])->save();
                }

                continue;
            }

            OrderItem::query()->create([
                'order_id' => $keeper->id,
                'product_id' => $productId,
                'amount' => (int) $item->amount,
            ]);
        }
    }

    /**
     * @return Collection<int, Order>
     */
    private function historyOrders(): Collection
    {
        return Order::query()
            ->with(['orderItems.product.productType', 'invoices', 'user'])
            ->where('name', 'like', HistoricalSalesOrderImporter::HISTORY_NAME_PREFIX.'%')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, Order>
     */
    private function freshUninvoicedHistoryOrders(): Collection
    {
        return $this->historyOrders()
            ->filter(fn (Order $order): bool => $this->salesInvoice($order) === null && $order->orderItems->isNotEmpty())
            ->values();
    }

    private function salesInvoice(Order $order): ?Invoice
    {
        $invoice = $order->invoices
            ->first(fn (Invoice $row): bool => ! $row->is_own_account && $row->looksLikeSalesInvoice());

        return $invoice instanceof Invoice ? $invoice : null;
    }

    /**
     * @return array<int, int>
     */
    private function leatherQuantities(Order $order): array
    {
        $map = [];

        foreach ($order->orderItems as $item) {
            $product = $item->product;
            if (! $product instanceof Product || $product->isCatalog()) {
                continue;
            }

            $map[(int) $product->id] = (int) $item->amount;
        }

        ksort($map);

        return $map;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function idMap(array $ids): array
    {
        $map = [];
        foreach ($ids as $id) {
            $map[(int) $id] = 1;
        }
        ksort($map);

        return $map;
    }

    /**
     * @param  array<int, int>  $left
     * @param  array<int, int>  $right
     */
    private function sameProductIds(array $left, array $right): bool
    {
        return array_keys($left) === array_keys($right);
    }

    private function amountsMatch(float $left, float $right): bool
    {
        return abs($left - $right) < 0.05;
    }

    private function withinWindow(Order $order, string $date): bool
    {
        $orderDate = optional($order->order_date)?->toDateString();
        if ($orderDate === null) {
            return false;
        }

        return abs(Carbon::parse($orderDate)->diffInDays(Carbon::parse($date))) <= self::DATE_WINDOW_DAYS;
    }
}

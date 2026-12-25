<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PendingOrderAutoConfirm
{
    public const EDIT_HOURS = 2;

    public function ensureSubmittedAtColumn(): void
    {
        if (! Schema::hasTable('orders') || Schema::hasColumn('orders', 'submitted_at')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->timestamp('submitted_at')->nullable()->after('order_date');
        });
    }

    public function backfillSubmittedAt(): int
    {
        $this->ensureSubmittedAtColumn();

        if (! Schema::hasTable('orders') || ! Schema::hasColumn('orders', 'submitted_at')) {
            return 0;
        }

        return DB::table('orders')
            ->where('status', OrderStatus::Pending->value)
            ->whereNull('submitted_at')
            ->update([
                'submitted_at' => DB::raw('COALESCE(created_at, updated_at)'),
            ]);
    }

    public function confirmExpired(): int
    {
        $this->backfillSubmittedAt();

        if (! Schema::hasTable('orders')) {
            return 0;
        }

        $cutoff = now()->subHours(self::EDIT_HOURS);
        $confirmed = 0;

        Order::query()
            ->where('status', OrderStatus::Pending)
            ->where(function ($query) use ($cutoff): void {
                $query->where('submitted_at', '<=', $cutoff)
                    ->orWhere(function ($inner) use ($cutoff): void {
                        $inner->whereNull('submitted_at')
                            ->where('created_at', '<=', $cutoff);
                    });
            })
            ->orderBy('id')
            ->each(function (Order $order) use (&$confirmed): void {
                $order->update(['status' => OrderStatus::Approved]);
                $confirmed++;
            });

        return $confirmed;
    }
}

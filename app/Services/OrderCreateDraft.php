<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Carbon;

class OrderCreateDraft
{
    /**
     * @return array{
     *     form: array<string, mixed>,
     *     quick_order: array{raw_text: string, lines: list<array<string, mixed>>, summary: string, warehouse_comment: string, user_id: int|null},
     *     order_cart_open: bool,
     *     updated_at: string
     * }|null
     */
    public static function forUser(User $user): ?array
    {
        $raw = $user->order_create_draft;
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $normalized = self::normalize($raw);

        return self::isEmpty($normalized) ? null : $normalized;
    }

    /**
     * @param  array{
     *     form?: array<string, mixed>,
     *     quick_order?: array<string, mixed>,
     *     order_cart_open?: bool
     * }  $payload
     * @return array{
     *     form: array<string, mixed>,
     *     quick_order: array{raw_text: string, lines: list<array<string, mixed>>, summary: string, warehouse_comment: string, user_id: int|null},
     *     order_cart_open: bool,
     *     updated_at: string
     * }|null
     */
    public static function save(User $user, array $payload): ?array
    {
        $normalized = self::normalize($payload);
        $normalized['updated_at'] = now()->toIso8601String();

        if (self::isEmpty($normalized)) {
            self::clear($user);

            return null;
        }

        $user->forceFill([
            'order_create_draft' => $normalized,
        ])->save();

        return $normalized;
    }

    public static function clear(User $user): void
    {
        if ($user->order_create_draft === null) {
            return;
        }

        $user->forceFill([
            'order_create_draft' => null,
        ])->save();
    }

    /**
     * @param  array{
     *     form: array<string, mixed>,
     *     quick_order: array{raw_text: string, lines: list<array<string, mixed>>, summary: string, warehouse_comment: string, user_id: int|null},
     *     order_cart_open: bool,
     *     updated_at?: string
     * }  $draft
     */
    public static function isEmpty(array $draft): bool
    {
        $form = $draft['form'] ?? [];
        $quick = $draft['quick_order'] ?? [];

        $amounts = collect($form['order_amounts'] ?? [])
            ->filter(fn ($amount): bool => (int) $amount > 0);
        $notes = collect($form['order_notes'] ?? [])
            ->filter(fn ($note): bool => trim((string) $note) !== '');

        $hasForm = filled($form['user_id'] ?? null)
            || filled($form['warehouse_comment'] ?? null)
            || filled($form['package_id'] ?? null)
            || filled($form['pallet_count'] ?? null)
            || $amounts->isNotEmpty()
            || $notes->isNotEmpty();

        $hasQuick = trim((string) ($quick['raw_text'] ?? '')) !== ''
            || trim((string) ($quick['summary'] ?? '')) !== ''
            || trim((string) ($quick['warehouse_comment'] ?? '')) !== ''
            || filled($quick['user_id'] ?? null)
            || (is_array($quick['lines'] ?? null) && $quick['lines'] !== []);

        return ! $hasForm && ! $hasQuick;
    }

    /**
     * @param  mixed  $raw
     * @return array{
     *     form: array<string, mixed>,
     *     quick_order: array{raw_text: string, lines: list<array<string, mixed>>, summary: string, warehouse_comment: string, user_id: int|null},
     *     order_cart_open: bool,
     *     updated_at: string
     * }
     */
    public static function normalize(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $form = is_array($raw['form'] ?? null) ? $raw['form'] : [];
        $quick = is_array($raw['quick_order'] ?? null) ? $raw['quick_order'] : [];

        $amounts = [];
        foreach ((array) ($form['order_amounts'] ?? []) as $productId => $amount) {
            $qty = (int) $amount;
            if ($qty <= 0) {
                continue;
            }
            $amounts[(string) (int) $productId] = $qty;
        }

        $notes = [];
        foreach ((array) ($form['order_notes'] ?? []) as $productId => $note) {
            $text = trim((string) $note);
            if ($text === '') {
                continue;
            }
            $notes[(string) (int) $productId] = $text;
        }

        $lines = [];
        foreach ((array) ($quick['lines'] ?? []) as $line) {
            if (is_array($line)) {
                $lines[] = $line;
            }
        }

        $updatedAt = (string) ($raw['updated_at'] ?? '');
        if ($updatedAt === '') {
            $updatedAt = Carbon::now()->toIso8601String();
        }

        return [
            'form' => [
                'user_id' => filled($form['user_id'] ?? null) ? (int) $form['user_id'] : null,
                'status' => filled($form['status'] ?? null) ? (string) $form['status'] : null,
                'package_id' => filled($form['package_id'] ?? null) ? (int) $form['package_id'] : null,
                'pallet_count' => filled($form['pallet_count'] ?? null) ? (int) $form['pallet_count'] : null,
                'shipping_cost' => filled($form['shipping_cost'] ?? null) ? (string) $form['shipping_cost'] : null,
                'warehouse_comment' => filled($form['warehouse_comment'] ?? null)
                    ? trim((string) $form['warehouse_comment'])
                    : null,
                'order_amounts' => $amounts,
                'order_notes' => $notes,
            ],
            'quick_order' => [
                'raw_text' => (string) ($quick['raw_text'] ?? ''),
                'lines' => $lines,
                'summary' => (string) ($quick['summary'] ?? ''),
                'warehouse_comment' => (string) ($quick['warehouse_comment'] ?? ''),
                'user_id' => filled($quick['user_id'] ?? null) ? (int) $quick['user_id'] : null,
            ],
            'order_cart_open' => (bool) ($raw['order_cart_open'] ?? false),
            'updated_at' => $updatedAt,
        ];
    }
}

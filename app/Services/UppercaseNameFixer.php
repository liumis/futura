<?php

namespace App\Services;

use App\Models\Color;
use App\Models\Contact;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Idempotent deploy repair: ALL-CAPS display names → title case.
 * Never touches codes (product_code, color_code, company_id, VAT, IBAN, …).
 */
class UppercaseNameFixer
{
    /**
     * Legal / corporate tokens kept in their canonical casing after title-case.
     *
     * @var array<string, string> uppercase match key → display form
     */
    private const PRESERVE = [
        'UAB' => 'UAB',
        'AB' => 'AB',
        'MB' => 'MB',
        'IĮ' => 'IĮ',
        'II' => 'IĮ',
        'VŠĮ' => 'VšĮ',
        'VSI' => 'VšĮ',
        'KŪB' => 'KŪB',
        'KUB' => 'KŪB',
        'TŪB' => 'TŪB',
        'TUB' => 'TŪB',
        'SRL' => 'SRL',
        'SRLS' => 'Srls',
        'SA' => 'S.A.',
        'S.A.' => 'S.A.',
        'S.A' => 'S.A.',
        'S.R.O.' => 'S.R.O.',
        'S.R.O' => 'S.R.O.',
        'SRO' => 'S.R.O.',
        'D.O.O.' => 'D.O.O.',
        'D.O.O' => 'D.O.O.',
        'DOO' => 'D.O.O.',
        'GMBH' => 'GmbH',
        'LTD' => 'Ltd',
        'LTD.' => 'Ltd.',
        'LDA' => 'LDA',
        'KFT' => 'KFT',
        'LLC' => 'LLC',
        'INC' => 'Inc',
        'INC.' => 'Inc.',
        'PLC' => 'PLC',
        'BV' => 'BV',
        'NV' => 'NV',
        'AG' => 'AG',
        'KG' => 'KG',
        'OY' => 'Oy',
        'OÜ' => 'OÜ',
        'OU' => 'OÜ',
        'AS' => 'AS',
        'SPA' => 'SpA',
        'S.P.A.' => 'S.p.A.',
        'SP.Z.O.O.' => 'Sp. z o.o.',
        'SP Z O O' => 'Sp. z o.o.',
        'CIF' => 'CIF',
        'C.I.F.' => 'C.I.F.',
        'C.I.F' => 'C.I.F.',
        'CO' => 'Co',
        'CO.' => 'Co.',
    ];

    /**
     * @return array{
     *     updated: int,
     *     changes: list<array{model: string, id: int, field: string, from: string, to: string}>
     * }
     */
    public static function run(bool $dryRun = false): array
    {
        $changes = [];
        $updated = 0;

        foreach ([
            self::fixColors(dryRun: $dryRun),
            self::fixProducts(dryRun: $dryRun),
            self::fixUsers(dryRun: $dryRun),
            self::fixContacts(dryRun: $dryRun),
        ] as $result) {
            $updated += $result['updated'];
            array_push($changes, ...$result['changes']);
        }

        return compact('updated', 'changes');
    }

    /**
     * @return array{updated: int, changes: list<array{model: string, id: int, field: string, from: string, to: string}>}
     */
    public static function fixColors(?Collection $rows = null, bool $dryRun = false): array
    {
        $rows ??= Color::query()->orderBy('id')->get();

        return self::fixModels($rows, Color::class, ['color_name'], $dryRun);
    }

    /**
     * @return array{updated: int, changes: list<array{model: string, id: int, field: string, from: string, to: string}>}
     */
    public static function fixProducts(?Collection $rows = null, bool $dryRun = false): array
    {
        $rows ??= Product::query()->orderBy('id')->get();
        $changes = [];
        $updated = 0;

        foreach ($rows as $product) {
            if (! $product instanceof Product) {
                continue;
            }

            $from = trim((string) ($product->name ?? ''));
            // Leather size meters ("20", "30") and empty — leave alone.
            if ($from === '' || is_numeric($from) || ! self::isAllUppercase($from)) {
                continue;
            }

            $to = self::titleCase($from);
            if ($to === $from) {
                continue;
            }

            $changes[] = [
                'model' => 'product',
                'id' => (int) $product->getKey(),
                'field' => 'name',
                'from' => $from,
                'to' => $to,
            ];

            if (! $dryRun) {
                $product->forceFill(['name' => $to])->save();
                $updated++;
            }
        }

        return [
            'updated' => $dryRun ? count($changes) : $updated,
            'changes' => $changes,
        ];
    }

    /**
     * @return array{updated: int, changes: list<array{model: string, id: int, field: string, from: string, to: string}>}
     */
    public static function fixUsers(?Collection $rows = null, bool $dryRun = false): array
    {
        $rows ??= User::query()->orderBy('id')->get();

        return self::fixModels($rows, User::class, ['company_name', 'name', 'surname'], $dryRun, 'user');
    }

    /**
     * @return array{updated: int, changes: list<array{model: string, id: int, field: string, from: string, to: string}>}
     */
    public static function fixContacts(?Collection $rows = null, bool $dryRun = false): array
    {
        $rows ??= Contact::query()->orderBy('id')->get();

        return self::fixModels($rows, Contact::class, ['company_name', 'contact_name'], $dryRun, 'contact');
    }

    public static function isAllUppercase(string $value): bool
    {
        $value = trim($value);
        if ($value === '' || preg_match('/\p{L}/u', $value) !== 1) {
            return false;
        }

        return mb_strtoupper($value, 'UTF-8') === $value
            && mb_strtolower($value, 'UTF-8') !== $value;
    }

    public static function titleCase(string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        if ($value === '') {
            return $value;
        }

        $titled = mb_convert_case($value, MB_CASE_TITLE, 'UTF-8');

        // Dotted initials / legal forms: S.w. → S.W., S.r.o. → S.R.O.
        $titled = (string) preg_replace_callback(
            '/(?:\p{L}\.){2,}\p{L}?\.?/u',
            static fn (array $m): string => mb_strtoupper($m[0], 'UTF-8'),
            $titled,
        );

        // Embedded codes (letters+digits): G03182870, VAT12 stay uppercase.
        $titled = (string) preg_replace_callback(
            '/\b(?=\p{L}*\d)[\p{L}\d]+\b/u',
            static fn (array $m): string => mb_strtoupper($m[0], 'UTF-8'),
            $titled,
        );

        // Undotted legal tokens: Srl → SRL, Ab → AB, Gmbh → GmbH, …
        $undotted = array_filter(
            self::PRESERVE,
            static fn (string $key): bool => ! str_contains($key, '.'),
            ARRAY_FILTER_USE_KEY,
        );
        $pattern = '/\b('.implode('|', array_map(
            static fn (string $token): string => preg_quote($token, '/'),
            array_keys($undotted),
        )).')\b/iu';

        return (string) preg_replace_callback(
            $pattern,
            static function (array $m) use ($undotted): string {
                $key = mb_strtoupper($m[1], 'UTF-8');

                return $undotted[$key] ?? $m[1];
            },
            $titled,
        );
    }

    /**
     * @param  Collection<int, mixed>  $rows
     * @param  list<string>  $fields
     * @return array{updated: int, changes: list<array{model: string, id: int, field: string, from: string, to: string}>}
     */
    private static function fixModels(
        Collection $rows,
        string $modelClass,
        array $fields,
        bool $dryRun,
        ?string $modelLabel = null,
    ): array {
        $label = $modelLabel ?? strtolower(class_basename($modelClass));
        $changes = [];
        $updated = 0;

        foreach ($rows as $row) {
            if (! $row instanceof $modelClass) {
                continue;
            }

            $patch = [];

            foreach ($fields as $field) {
                $from = trim((string) ($row->getAttribute($field) ?? ''));
                if ($from === '' || ! self::isAllUppercase($from)) {
                    continue;
                }

                $to = self::titleCase($from);
                if ($to === $from) {
                    continue;
                }

                $patch[$field] = $to;
                $changes[] = [
                    'model' => $label,
                    'id' => (int) $row->getKey(),
                    'field' => $field,
                    'from' => $from,
                    'to' => $to,
                ];
            }

            if ($patch === []) {
                continue;
            }

            if (! $dryRun) {
                $row->forceFill($patch)->save();
                $updated++;
            }
        }

        return [
            'updated' => $dryRun ? count(array_unique(array_column($changes, 'id'))) : $updated,
            'changes' => $changes,
        ];
    }
}

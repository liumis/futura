<?php

namespace App\Services;

use App\Filament\Admin\Resources\Cargos\CargoResource;
use App\Models\Color;
use App\Models\Collection as ProductCollection;
use App\Models\Product;
use Illuminate\Support\Collection;

class CargoQuickOrderParser
{
    /** Default roll length when product size is unknown (meters). */
    public const DEFAULT_ROLL_METERS = 25.0;

    public function __construct(
        protected ExternalStockExcelParser $codes = new ExternalStockExcelParser,
    ) {}

    /**
     * @return list<array{
     *     product_id: ?int,
     *     code: string,
     *     label: string,
     *     amount: int,
     *     unit: string,
     *     matched: bool,
     *     stock: int|null,
     *     size_meters: float|null,
     *     detail: string,
     *     confidence: string,
     *     needs_confirmation: bool,
     *     confirmed: bool,
     *     warning: string
     * }>
     */
    public function parse(string $text, ?int $supplierId = null): array
    {
        $products = $this->productsForSupplier($supplierId);
        $index = $this->buildIndex($products);
        $collections = $this->knownCollections($products);
        $candidates = $this->extractCandidates($text, $collections);

        if ($candidates === []) {
            return [];
        }

        $merged = [];

        foreach ($candidates as $candidate) {
            $match = $this->matchProductDetailed(
                $candidate['code'],
                $index,
                $products,
                $collections,
                (string) ($candidate['collection_hint'] ?? ''),
                (string) ($candidate['collection_confidence'] ?? 'high'),
            );

            $product = $match['product'];
            $amount = $this->normalizeAmount(
                $candidate['amount'],
                $candidate['unit'],
                $product,
            );

            if ($amount <= 0) {
                continue;
            }

            $key = $product?->getKey() ?? ('unmatched:'.$this->codes->normalizeCode($candidate['code']));
            $confidence = $product ? $match['confidence'] : 'none';
            $needsConfirmation = $product !== null && in_array($confidence, ['medium', 'low'], true);
            $warning = $product ? $match['warning'] : 'Not matched — check code / collection';

            if (! isset($merged[$key])) {
                $size = $product?->sizeMeters();
                $merged[$key] = [
                    'product_id' => $product?->getKey(),
                    'code' => $product?->alternative_code
                        ?: $product?->product_code
                        ?: $candidate['code'],
                    'label' => $product
                        ? $this->productLabel($product)
                        : 'Not found: '.$candidate['code'],
                    'amount' => 0,
                    'unit' => $product?->sizeMeters() ? 'rolls' : 'vnt',
                    'matched' => $product !== null,
                    'stock' => $product ? (int) $product->current_amount : null,
                    'size_meters' => $size,
                    'detail' => '',
                    'confidence' => $confidence,
                    'needs_confirmation' => $needsConfirmation,
                    'confirmed' => false,
                    'warning' => $warning,
                ];
            } else {
                $merged[$key]['confidence'] = $this->worseConfidence(
                    (string) $merged[$key]['confidence'],
                    $confidence,
                );
                $merged[$key]['needs_confirmation'] = $merged[$key]['matched']
                    && in_array($merged[$key]['confidence'], ['medium', 'low'], true);
                if ($warning !== '' && $merged[$key]['warning'] === '') {
                    $merged[$key]['warning'] = $warning;
                } elseif ($warning !== '' && ! str_contains((string) $merged[$key]['warning'], $warning)) {
                    $merged[$key]['warning'] = trim($merged[$key]['warning'].'; '.$warning);
                }
            }

            $merged[$key]['amount'] += $amount;
        }

        return array_values(array_map(function (array $line): array {
            $line['detail'] = $this->detailLine($line);

            return $line;
        }, $merged));
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    public function summary(array $lines): string
    {
        $rows = ['Užsakymas:'];

        foreach ($lines as $line) {
            if (! ($line['matched'] ?? false) || (int) ($line['amount'] ?? 0) <= 0) {
                continue;
            }

            $suffix = '';
            if (($line['needs_confirmation'] ?? false) && ! ($line['confirmed'] ?? false)) {
                $suffix = ' ⚠';
            }

            $rows[] = sprintf(
                '%s — %d %s%s',
                (string) ($line['code'] ?? ''),
                (int) $line['amount'],
                (string) ($line['unit'] ?? 'vnt'),
                $suffix,
            );
        }

        if (count($rows) === 1) {
            $rows[] = '(no matched items)';
        }

        return implode("\n", $rows);
    }

    /**
     * Lines that still need an explicit confirm before apply.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public function unconfirmedSoftMatches(array $lines): array
    {
        return array_values(array_filter(
            $lines,
            fn (array $line): bool => ($line['matched'] ?? false)
                && ($line['needs_confirmation'] ?? false)
                && ! ($line['confirmed'] ?? false)
                && (int) ($line['amount'] ?? 0) > 0,
        ));
    }

    /**
     * @param  array<string, string>  $collections  normalized => display name
     * @return list<array{code: string, amount: float, unit: string, collection_hint?: string, collection_confidence?: string}>
     */
    protected function extractCandidates(string $text, array $collections = []): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = preg_split("/\n+/", $text) ?: [];
        $candidates = [];
        $currentCollection = null;
        $currentCollectionConfidence = 'high';

        foreach ($lines as $line) {
            $line = rtrim(trim($line), " \t,;");
            if ($line === '') {
                continue;
            }

            if (preg_match('/^(užsakymas|order|quantity|kiekis|product|preke)\b/iu', $line)) {
                continue;
            }

            $header = $this->matchCollectionHeader($line, $collections);
            if ($header !== null) {
                $currentCollection = $header['name'];
                $currentCollectionConfidence = $header['confidence'];

                continue;
            }

            $segments = $this->splitLineIntoItemSegments($line);
            $lineCollection = $currentCollection;
            $lineCollectionConfidence = $currentCollectionConfidence;

            foreach ($segments as $segment) {
                $segment = rtrim(trim($segment), " \t,;");
                $segment = preg_replace('/^[\-\x{2013}\x{2014}*•·]+\s*/u', '', $segment) ?? $segment;
                if ($segment === '') {
                    continue;
                }

                if ($lineCollection !== null) {
                    $underCollection = $this->parseColorQtyLine($segment);
                    if ($underCollection !== null) {
                        $candidates[] = [
                            'code' => $lineCollection.' '.$underCollection['color'],
                            'amount' => $underCollection['amount'],
                            'unit' => $underCollection['unit'],
                            'collection_hint' => $lineCollection,
                            'collection_confidence' => $lineCollectionConfidence,
                        ];

                        continue;
                    }
                }

                // Bare color code / short token under an active collection
                if ($lineCollection !== null && preg_match('/^(?P<color>\d{1,8}|[A-Za-z][A-Za-z0-9 ]{0,40})$/u', $segment, $m)) {
                    $candidates[] = [
                        'code' => $lineCollection.' '.trim($m['color']),
                        'amount' => 1.0,
                        'unit' => '',
                        'collection_hint' => $lineCollection,
                        'collection_confidence' => $lineCollectionConfidence,
                    ];

                    continue;
                }

                if (mb_strlen($segment) < 2) {
                    continue;
                }

                $parsed = $this->parseLine($segment, $collections);
                if ($parsed !== null) {
                    if ($lineCollection !== null && ! isset($parsed['collection_hint'])) {
                        $parsed['collection_hint'] = $lineCollection;
                        $parsed['collection_confidence'] = $lineCollectionConfidence;
                    }
                    if (isset($parsed['collection_hint'])) {
                        $lineCollection = (string) $parsed['collection_hint'];
                        $lineCollectionConfidence = (string) ($parsed['collection_confidence'] ?? $lineCollectionConfidence);
                    }
                    $candidates[] = $parsed;
                }
            }
        }

        if ($candidates === []) {
            $candidates = $this->parseLoosePairs($text);
        }

        return $candidates;
    }

    /**
     * @param  array<string, string>  $collections
     * @return array{name: string, confidence: string, warning: string}|null
     */
    protected function matchCollectionHeader(string $line, array $collections): ?array
    {
        if ($collections === []) {
            return null;
        }

        if (preg_match('/\d/u', $line) || preg_match('/(?:—|-|–|:|=)/u', $line)) {
            return null;
        }

        return $this->resolveCollectionName($line, $collections);
    }

    /**
     * Fuzzy-resolve a typed collection token to a known catalog name.
     *
     * @param  array<string, string>  $collections
     * @return array{name: string, confidence: string, warning: string}|null
     */
    protected function resolveCollectionName(string $token, array $collections): ?array
    {
        $normalized = $this->codes->normalizeCode($token);
        if ($normalized === '') {
            return null;
        }

        if (isset($collections[$normalized])) {
            return [
                'name' => $collections[$normalized],
                'confidence' => 'high',
                'warning' => '',
            ];
        }

        $bestName = null;
        $bestScore = 0.0;

        foreach ($collections as $norm => $display) {
            if ($norm === '') {
                continue;
            }

            similar_text($normalized, $norm, $pct);
            $maxLen = max(strlen($normalized), strlen($norm));
            $lev = $maxLen > 0
                ? (1 - (levenshtein($normalized, $norm) / $maxLen)) * 100
                : 0.0;
            // Prefix / contained typos (agnona vs agnonna)
            $containBoost = 0.0;
            if (str_contains($norm, $normalized) || str_contains($normalized, $norm)) {
                $containBoost = 12.0;
            }

            $score = max($pct, $lev) + $containBoost;
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestName = $display;
            }
        }

        if ($bestName === null) {
            return null;
        }

        if ($bestScore >= 92) {
            return [
                'name' => $bestName,
                'confidence' => 'high',
                'warning' => '',
            ];
        }

        if ($bestScore >= 78) {
            return [
                'name' => $bestName,
                'confidence' => 'medium',
                'warning' => sprintf('Soft collection match: “%s” → %s', $token, $bestName),
            ];
        }

        if ($bestScore >= 62) {
            return [
                'name' => $bestName,
                'confidence' => 'low',
                'warning' => sprintf('Weak collection match: “%s” → %s — confirm', $token, $bestName),
            ];
        }

        return null;
    }

    protected function unitRegex(): string
    {
        return 'full\s+rolls?|rolls?|rit(?:imas|imai|us)?|items?|itm|vnt|pcs?|pc|lm|meters?|m';
    }

    /**
     * @return array<string, float>
     */
    protected function wordQuantities(): array
    {
        return [
            'one' => 1.0,
            'a' => 1.0,
            'an' => 1.0,
            'single' => 1.0,
            'vienas' => 1.0,
            'viena' => 1.0,
            'vieną' => 1.0,
            'two' => 2.0,
            'du' => 2.0,
            'dvi' => 2.0,
            'three' => 3.0,
            'trys' => 3.0,
            'tris' => 3.0,
            'four' => 4.0,
            'keturi' => 4.0,
            'five' => 5.0,
            'penki' => 5.0,
        ];
    }

    protected function normalizeUnitToken(string $unit): string
    {
        $unit = strtolower(trim(preg_replace('/\s+/u', ' ', $unit) ?? $unit));

        if ($unit === '') {
            return '';
        }

        if (preg_match('/^(m|lm|meters?)$/u', $unit)) {
            return 'm';
        }

        if (preg_match('/roll|rit|item|itm|vnt|pcs?|pc|full/u', $unit)) {
            return 'rolls';
        }

        return $unit;
    }

    /**
     * Pull qty/unit from the end of a paste line so SKU digits are never eaten as quantity.
     *
     * @return array{line: string, amount: float, unit: string, found: bool}
     */
    protected function extractTrailingQuantity(string $line): array
    {
        $line = rtrim(trim($line), " \t,;");
        $unit = $this->unitRegex();
        $words = array_keys($this->wordQuantities());
        usort($words, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $wordAlt = implode('|', array_map(static fn (string $w): string => preg_quote($w, '/'), $words));

        // "AG135 NAVY – 1 full roll" / "101 - 10" / "code — 3 vnt"
        if (preg_match(
            '/^(?P<head>.+)\s+(?:—|–|:|=|-)\s*(?P<qty>\d+(?:[.,]\d+)?)\s*(?P<unit>'.$unit.')?\s*$/iu',
            $line,
            $m,
        )) {
            return [
                'line' => rtrim(trim($m['head']), " \t,;"),
                'amount' => (float) str_replace(',', '.', $m['qty']),
                'unit' => $this->normalizeUnitToken($m['unit'] ?? ''),
                'found' => true,
            ];
        }

        // Em/en dash without spaces: "CODE—3"
        if (preg_match(
            '/^(?P<head>.+?)(?:—|–)\s*(?P<qty>\d+(?:[.,]\d+)?)\s*(?P<unit>'.$unit.')?\s*$/iu',
            $line,
            $m,
        )) {
            return [
                'line' => rtrim(trim($m['head']), " \t,;"),
                'amount' => (float) str_replace(',', '.', $m['qty']),
                'unit' => $this->normalizeUnitToken($m['unit'] ?? ''),
                'found' => true,
            ];
        }

        // "… 3 rit" / "… 1 full roll" (unit required so sizes like -30 stay in the code)
        if (preg_match(
            '/^(?P<head>.+[A-Za-z0-9])\s+(?P<qty>\d+(?:[.,]\d+)?)\s+(?P<unit>'.$unit.')\s*$/iu',
            $line,
            $m,
        )) {
            return [
                'line' => rtrim(trim($m['head']), " \t,;"),
                'amount' => (float) str_replace(',', '.', $m['qty']),
                'unit' => $this->normalizeUnitToken($m['unit'] ?? ''),
                'found' => true,
            ];
        }

        // Word qty: "single itm", "one roll", "vienas ritimas"
        if ($wordAlt !== '' && preg_match(
            '/^(?P<head>.+?)(?:\s+(?:—|–|:|=|-))?\s+(?P<word>'.$wordAlt.')\s*(?P<unit>'.$unit.')?\s*$/iu',
            $line,
            $m,
        )) {
            $word = strtolower($m['word']);

            return [
                'line' => rtrim(trim($m['head']), " \t,;"),
                'amount' => $this->wordQuantities()[$word] ?? 1.0,
                'unit' => $this->normalizeUnitToken($m['unit'] ?? ''),
                'found' => true,
            ];
        }

        // Bare unit/descriptor = 1 item: "… full roll", "… roll"
        if (preg_match(
            '/^(?P<head>.+?)(?:\s+(?:—|–|:|=|-))?\s+(?P<unit>'.$unit.')\s*$/iu',
            $line,
            $m,
        )) {
            return [
                'line' => rtrim(trim($m['head']), " \t,;"),
                'amount' => 1.0,
                'unit' => $this->normalizeUnitToken($m['unit'] ?? ''),
                'found' => true,
            ];
        }

        // Trailing bare number after a code/name: "AG102ARCTIC-30 2", "Arctic 20"
        if (preg_match(
            '/^(?P<head>[A-Za-z][A-Za-z0-9\-\/]*(?:\s+[A-Za-z][A-Za-z0-9\-\/]*){0,4}|[A-Za-z]*\d{2,5}[A-Za-z0-9\-\/]*|\d{1,8})\s+(?P<qty>\d+(?:[.,]\d+)?)\s*$/u',
            $line,
            $m,
        )) {
            return [
                'line' => rtrim(trim($m['head']), " \t,;"),
                'amount' => (float) str_replace(',', '.', $m['qty']),
                'unit' => '',
                'found' => true,
            ];
        }

        return [
            'line' => $line,
            'amount' => 1.0,
            'unit' => '',
            'found' => false,
        ];
    }

    /**
     * Split one physical paste line into multiple order positions.
     * Keeps decimal commas (e.g. 2,5) intact; splits on "," / ";" before a new color/SKU.
     *
     * @return list<string>
     */
    protected function splitLineIntoItemSegments(string $line): array
    {
        $line = rtrim(trim($line), " \t,;");
        if ($line === '') {
            return [];
        }

        $segments = preg_split(
            '/\s*[,;]\s*(?=(?:\d{1,8}|[A-Za-z][A-Za-z0-9\-\/]{2,})\s*(?:(?:—|-|–|:|=)\s*)?\d)/u',
            $line,
        );

        if ($segments === false || count($segments) <= 1) {
            return [$line];
        }

        return array_values(array_filter(
            array_map(static fn (string $segment): string => rtrim(trim($segment), " \t,;"), $segments),
            static fn (string $segment): bool => $segment !== '',
        ));
    }

    /**
     * @return array{color: string, amount: float, unit: string}|null
     */
    protected function parseColorQtyLine(string $line): ?array
    {
        $line = rtrim(trim($line), " \t,;");
        $extracted = $this->extractTrailingQuantity($line);
        $color = trim($extracted['line']);

        if ($color === '' || ! $extracted['found']) {
            return null;
        }

        if (! preg_match('/^(\d{1,8}|[A-Za-z][A-Za-z0-9]*(?:\s+[A-Za-z][A-Za-z0-9]*){0,6})$/u', $color)) {
            return null;
        }

        return [
            'color' => $color,
            'amount' => $extracted['amount'],
            'unit' => $extracted['unit'],
        ];
    }

    /**
     * @param  array<string, string>  $collections
     * @return array{code: string, amount: float, unit: string, collection_hint?: string, collection_confidence?: string}|null
     */
    protected function parseLine(string $line, array $collections = []): ?array
    {
        $line = rtrim(trim($line), " \t,;");
        if ($line === '') {
            return null;
        }

        // "3 x CODE" / "2×AG135"
        $unit = $this->unitRegex();
        if (preg_match(
            '/^(?P<qty>\d+(?:[.,]\d+)?)\s*(?P<unit>'.$unit.')?\s*[x×*]\s*(?P<code>.+)$/iu',
            $line,
            $m,
        )) {
            $identity = $this->parseIdentityCode(trim($m['code']), $collections);
            if ($identity === null) {
                return null;
            }

            return array_merge($identity, [
                'amount' => (float) str_replace(',', '.', $m['qty']),
                'unit' => $this->normalizeUnitToken($m['unit'] ?? ''),
            ]);
        }

        $extracted = $this->extractTrailingQuantity($line);
        $identity = $this->parseIdentityCode($extracted['line'], $collections);
        if ($identity === null) {
            return null;
        }

        return array_merge($identity, [
            'amount' => $extracted['amount'],
            'unit' => $extracted['unit'],
        ]);
    }

    /**
     * Turn the product side of a line into a matchable code (+ optional collection hint).
     *
     * @param  array<string, string>  $collections
     * @return array{code: string, collection_hint?: string, collection_confidence?: string}|null
     */
    protected function parseIdentityCode(string $identity, array $collections = []): ?array
    {
        $identity = rtrim(trim($identity), " \t,;");
        if ($identity === '') {
            return null;
        }

        // Bare color / number (matched later under collection or uniqueness)
        if (preg_match('/^(?P<code>\d{1,8})$/u', $identity, $m)) {
            return ['code' => $m['code']];
        }

        // Spaced collection + color: "Agnona 101", "agnana 135 NAVY"
        if ($collections !== [] && preg_match(
            '/^(?P<collection>[A-Za-z][A-Za-z0-9\/\-]*(?:\s+[A-Za-z][A-Za-z0-9\/\-]*){0,5})\s+(?P<color>\d{1,8}(?:\s+[A-Za-z][A-Za-z0-9]*)*|[A-Za-z][A-Za-z0-9]*(?:\s+[A-Za-z][A-Za-z0-9]*){0,4})$/u',
            $identity,
            $m,
        )) {
            $resolved = $this->resolveCollectionName($m['collection'], $collections);
            if ($resolved !== null) {
                return [
                    'code' => $resolved['name'].' '.trim($m['color']),
                    'collection_hint' => $resolved['name'],
                    'collection_confidence' => $resolved['confidence'],
                ];
            }
        }

        // Glued or short: "AGnona135 NAVY", "AG135 NAVY", "AGNONA135", "AG135-30"
        if (preg_match(
            '/^(?P<pre>[A-Za-z][A-Za-z]*)(?P<num>\d{2,5})(?:\s*(?:-|–|—)?\s*(?P<size>\d{2,3}))?(?:\s+(?P<color>[A-Za-z][A-Za-z0-9]*(?:\s+[A-Za-z][A-Za-z0-9]*){0,3}))?$/u',
            $identity,
            $m,
        )) {
            $pre = $m['pre'];
            $num = $m['num'];
            $colorName = trim($m['color'] ?? '');
            $size = trim($m['size'] ?? '');

            $resolved = strlen($pre) >= 3
                ? $this->resolveCollectionName($pre, $collections)
                : null;

            if ($resolved !== null) {
                $code = $resolved['name'].' '.$num;
                if ($colorName !== '') {
                    $code .= ' '.$colorName;
                }

                return [
                    'code' => $code,
                    'collection_hint' => $resolved['name'],
                    'collection_confidence' => $resolved['confidence'],
                ];
            }

            // Keep short catalog stems like AG135 / AG135 NAVY / AG135-30
            $code = $pre.$num;
            if ($size !== '') {
                $code .= '-'.$size;
            }
            if ($colorName !== '') {
                $code .= ' '.$colorName;
            }

            return ['code' => $code];
        }

        // Full SKU / free-form token
        if (preg_match('/^[A-Za-z][A-Za-z0-9\-\/\s]{1,}$/u', $identity)) {
            return ['code' => preg_replace('/\s+/u', ' ', $identity) ?? $identity];
        }

        if (mb_strlen($identity) >= 2) {
            return ['code' => $identity];
        }

        return null;
    }

    /**
     * @return list<array{code: string, amount: float, unit: string}>
     */
    protected function parseLoosePairs(string $text): array
    {
        $candidates = [];

        if (preg_match_all(
            '/\b(?P<code>[A-Za-z]{2,}\d{2,5}[A-Za-z0-9\-\/]*)\b/u',
            $text,
            $matches,
            PREG_SET_ORDER,
        )) {
            foreach ($matches as $m) {
                $code = $m['code'];
                $normalized = $this->codes->normalizeCode($code);
                if (strlen($normalized) < 5) {
                    continue;
                }

                $candidates[] = [
                    'code' => $code,
                    'amount' => 1.0,
                    'unit' => '',
                ];
            }
        }

        return $candidates;
    }

    /**
     * Orders are in items/rolls. Only an explicit meters unit converts to rolls.
     */
    protected function normalizeAmount(float $amount, string $unit, ?Product $product): int
    {
        $resolved = $this->resolveUnit($unit);
        $size = $product?->sizeMeters() ?: self::DEFAULT_ROLL_METERS;

        if ($resolved === 'm') {
            return max(1, (int) round($amount / $size));
        }

        return max(0, (int) round($amount));
    }

    protected function resolveUnit(string $unit): string
    {
        $unit = $this->normalizeUnitToken($unit);

        if ($unit === 'm') {
            return 'm';
        }

        return 'rolls';
    }

    protected function productLabel(Product $product): string
    {
        $product->loadMissing('color.collection');
        $collection = $product->color?->collection?->name;
        $color = trim(implode(' ', array_filter([
            $product->color?->color_code,
            $product->color?->color_name,
        ])));

        $size = $product->sizeMeters();

        return trim(implode(' · ', array_filter([
            $collection,
            $color !== '' ? $color : null,
            $size ? $size.' m' : null,
            $product->product_code,
        ])));
    }

    /**
     * @param  array<string, mixed>  $line
     */
    protected function detailLine(array $line): string
    {
        if (! ($line['matched'] ?? false)) {
            return (string) ($line['warning'] ?: 'Not matched');
        }

        $amount = (int) ($line['amount'] ?? 0);
        $size = $line['size_meters'] ?? null;
        $stock = $line['stock'];
        $parts = [];

        if ($size) {
            $meters = $amount * (float) $size;
            $parts[] = sprintf(
                '%d rit × %s m = %s m · stock %s',
                $amount,
                rtrim(rtrim(number_format((float) $size, 2, '.', ''), '0'), '.'),
                rtrim(rtrim(number_format($meters, 2, '.', ''), '0'), '.'),
                $stock === null ? '—' : $stock,
            );
        } else {
            $parts[] = sprintf('%d rit · stock %s', $amount, $stock === null ? '—' : $stock);
        }

        if (($line['warning'] ?? '') !== '') {
            $parts[] = (string) $line['warning'];
        }

        return implode(' · ', $parts);
    }

    /**
     * @return Collection<int, Product>
     */
    protected function productsForSupplier(?int $supplierId): Collection
    {
        $query = Product::query()
            ->artificialLeather()
            ->with(['color.collection']);

        if ($supplierId !== null) {
            $ids = CargoResource::productIdsForSupplier($supplierId);

            if ($ids === []) {
                return collect();
            }

            $query->whereIn('id', $ids);
        }

        return $query->get();
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array<string, string> normalized => display name
     */
    protected function knownCollections(Collection $products): array
    {
        $collections = [];

        foreach ($products as $product) {
            $name = trim((string) ($product->color?->collection?->name ?? ''));
            if ($name === '') {
                continue;
            }

            $collections[$this->codes->normalizeCode($name)] = $name;
        }

        return $collections;
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array{
     *     codes: array<string, Product>,
     *     suffixes: array<string, Product>,
     *     prefixes: list<array{prefix: string, size: string, product: Product}>,
     *     collectionColors: array<string, Product>,
     *     colorCodes: array<string, list<Product>>
     * }
     */
    protected function buildIndex(Collection $products): array
    {
        $codes = [];
        $suffixes = [];
        $prefixes = [];
        $collectionColors = [];
        $colorCodes = [];

        foreach ($products as $product) {
            foreach ([$product->product_code, $product->alternative_code, $product->dsv_code] as $code) {
                $normalized = $this->codes->normalizeCode((string) $code);
                if ($normalized === '') {
                    continue;
                }

                $codes[$normalized] = isset($codes[$normalized])
                    ? $this->preferRollProduct($codes[$normalized], $product)
                    : $product;
            }

            $collection = $this->codes->normalizeCode((string) ($product->color?->collection?->name ?? ''));
            $colorCode = $this->codes->normalizeCode((string) ($product->color?->color_code ?? ''));
            $colorName = $this->codes->normalizeCode((string) ($product->color?->color_name ?? ''));
            $size = $this->codes->normalizeCode((string) $product->name);

            $reconstructed = $collection.$colorCode.$colorName.$size;
            if ($reconstructed !== '') {
                $codes[$reconstructed] = isset($codes[$reconstructed])
                    ? $this->preferRollProduct($codes[$reconstructed], $product)
                    : $product;
            }

            // Stem keys without roll size: AG135, AG135NAVY, AGNONA135NAVY
            foreach ([$product->product_code, $product->alternative_code] as $rawCode) {
                $normalized = $this->codes->normalizeCode((string) $rawCode);
                if ($normalized === '') {
                    continue;
                }

                $stems = [$normalized];
                if ($size !== '' && str_ends_with($normalized, $size) && strlen($normalized) > strlen($size)) {
                    $stems[] = substr($normalized, 0, -strlen($size));
                }

                foreach ($stems as $stem) {
                    if ($stem === '') {
                        continue;
                    }

                    $codes[$stem] = isset($codes[$stem])
                        ? $this->preferRollProduct($codes[$stem], $product)
                        : $product;

                    if ($colorName !== '' && ! str_ends_with($stem, $colorName)) {
                        $withName = $stem.$colorName;
                        $codes[$withName] = isset($codes[$withName])
                            ? $this->preferRollProduct($codes[$withName], $product)
                            : $product;
                    }
                }
            }

            if ($colorCode !== '') {
                $colorCodes[$colorCode] ??= [];
                $colorCodes[$colorCode][] = $product;
            }

            foreach (array_filter([$colorCode, $colorName]) as $colorKey) {
                if ($collection === '' || $colorKey === '') {
                    continue;
                }

                $collectionColorKey = $collection.$colorKey;
                if (! isset($collectionColors[$collectionColorKey])) {
                    $collectionColors[$collectionColorKey] = $product;
                } else {
                    $collectionColors[$collectionColorKey] = $this->preferRollProduct(
                        $collectionColors[$collectionColorKey],
                        $product,
                    );
                }

                $codes[$collectionColorKey] = $collectionColors[$collectionColorKey];

                if ($colorCode !== '' && $colorName !== '' && $colorKey === $colorCode) {
                    $withBoth = $collection.$colorCode.$colorName;
                    $codes[$withBoth] = isset($codes[$withBoth])
                        ? $this->preferRollProduct($codes[$withBoth], $product)
                        : $product;
                    $collectionColors[$withBoth] = $codes[$withBoth];
                }
            }

            if ($colorCode !== '' && $colorName !== '' && $size !== '') {
                $suffix = $colorCode.$colorName.$size;
                if (! isset($suffixes[$suffix])) {
                    $suffixes[$suffix] = $product;
                }
            }

            if ($collection !== '' && $colorCode !== '' && $size !== '') {
                $prefixes[] = [
                    'prefix' => $collection.$colorCode,
                    'size' => $size,
                    'product' => $product,
                ];
            }
        }

        usort(
            $prefixes,
            fn (array $left, array $right): int => strlen($right['prefix']) <=> strlen($left['prefix']),
        );

        return compact('codes', 'suffixes', 'prefixes', 'collectionColors', 'colorCodes');
    }

    /**
     * Candidate normalized keys for a pasted identity (AG135 NAVY, AGnona135, …).
     *
     * @param  array<string, string>  $collections
     * @return list<string>
     */
    protected function identityLookupKeys(string $code, array $collections, string $collectionHint = ''): array
    {
        $normalized = $this->codes->normalizeCode($code);
        $keys = [];
        $push = static function (string $key) use (&$keys): void {
            if ($key !== '' && ! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        };

        $push($normalized);

        if (preg_match('/^(?P<pre>[A-Z]*?)(?P<num>\d{2,5})(?P<name>[A-Z]*)$/', $normalized, $m)) {
            $push($m['pre'].$m['num']);
            $push($m['pre'].$m['num'].$m['name']);
            if ($m['name'] !== '') {
                $push($m['pre'].$m['name']);
            }

            if ($m['pre'] !== '') {
                $resolved = $this->resolveCollectionName($m['pre'], $collections);
                if ($resolved !== null) {
                    $col = $this->codes->normalizeCode($resolved['name']);
                    $push($col.$m['num']);
                    $push($col.$m['num'].$m['name']);
                    if ($m['name'] !== '') {
                        $push($col.$m['name']);
                    }
                }
            }
        }

        if ($collectionHint !== '') {
            $hint = $this->codes->normalizeCode($collectionHint);
            $push($hint.$normalized);
            if (preg_match('/^(?P<num>\d{2,5})(?P<name>[A-Z]*)$/', $normalized, $m)) {
                $push($hint.$m['num']);
                $push($hint.$m['num'].$m['name']);
                if ($m['name'] !== '') {
                    $push($hint.$m['name']);
                }
            }
        }

        return $keys;
    }

    /**
     * @param  array{
     *     codes: array<string, Product>,
     *     suffixes: array<string, Product>,
     *     prefixes: list<array{prefix: string, size: string, product: Product}>,
     *     collectionColors: array<string, Product>,
     *     colorCodes: array<string, list<Product>>
     * }  $index
     * @param  Collection<int, Product>  $products
     * @param  array<string, string>  $collections
     * @return array{product: ?Product, confidence: string, warning: string}
     */
    protected function matchProductDetailed(
        string $code,
        array $index,
        Collection $products,
        array $collections,
        string $collectionHint = '',
        string $collectionConfidence = 'high',
    ): array {
        $normalized = $this->codes->normalizeCode($code);
        $warning = '';
        $confidence = $collectionConfidence !== '' ? $collectionConfidence : 'high';

        $lookupKeys = $this->identityLookupKeys($code, $collections, $collectionHint);
        foreach ($lookupKeys as $key) {
            if ($key === '') {
                continue;
            }

            $product = $index['codes'][$key] ?? $index['collectionColors'][$key] ?? null;
            if ($product !== null) {
                return [
                    'product' => $product,
                    'confidence' => $this->worseConfidence('high', $confidence),
                    'warning' => $confidence === 'high' ? '' : $this->softCollectionWarning($collectionHint, $confidence),
                ];
            }
        }

        // "Agnona 101" / "Agnona 135 NAVY" / fuzzy collection + color token(s)
        $parts = preg_split('/\s+/u', trim($code)) ?: [];
        if (count($parts) >= 2) {
            $resolved = null;
            $colorTokens = [];

            for ($take = min(count($parts) - 1, 3); $take >= 1; $take--) {
                $colToken = implode(' ', array_slice($parts, 0, $take));
                $resolved = $this->resolveCollectionName($colToken, $collections);
                if ($resolved !== null) {
                    $colorTokens = array_slice($parts, $take);
                    break;
                }
            }

            if ($resolved === null) {
                $colorToken = (string) array_pop($parts);
                $colToken = implode(' ', $parts);
                $resolved = $this->resolveCollectionName($colToken, $collections);
                $colorTokens = $resolved !== null ? [$colorToken] : [];
            }

            if ($resolved !== null && $colorTokens !== []) {
                $colorJoined = implode(' ', $colorTokens);
                $keyAlt = $this->codes->normalizeCode($resolved['name']).$this->codes->normalizeCode($colorJoined);
                $key = $this->codes->normalizeCode($resolved['name'].$colorJoined);
                $product = $index['codes'][$key]
                    ?? $index['codes'][$keyAlt]
                    ?? $index['collectionColors'][$keyAlt]
                    ?? null;

                // Also try first token as color code and rest as name: 135 NAVY
                if ($product === null && count($colorTokens) >= 2) {
                    $num = $this->codes->normalizeCode($colorTokens[0]);
                    $name = $this->codes->normalizeCode(implode('', array_slice($colorTokens, 1)));
                    foreach ([
                        $this->codes->normalizeCode($resolved['name']).$num,
                        $this->codes->normalizeCode($resolved['name']).$num.$name,
                        $this->codes->normalizeCode($resolved['name']).$name,
                    ] as $variant) {
                        $product = $index['codes'][$variant] ?? $index['collectionColors'][$variant] ?? null;
                        if ($product !== null) {
                            break;
                        }
                    }
                }

                if ($product !== null) {
                    return [
                        'product' => $product,
                        'confidence' => $this->worseConfidence($resolved['confidence'], $confidence),
                        'warning' => $resolved['warning'],
                    ];
                }
            }
        }

        foreach ($index['suffixes'] as $suffix => $product) {
            if ($suffix !== '' && str_ends_with($normalized, $suffix)) {
                return [
                    'product' => $product,
                    'confidence' => $this->worseConfidence('medium', $confidence),
                    'warning' => 'Matched by code suffix — confirm',
                ];
            }
        }

        foreach ($index['prefixes'] as $candidate) {
            if (
                str_starts_with($normalized, $candidate['prefix'])
                && str_ends_with($normalized, $candidate['size'])
            ) {
                return [
                    'product' => $candidate['product'],
                    'confidence' => $this->worseConfidence('medium', $confidence),
                    'warning' => 'Matched by collection+color prefix — confirm',
                ];
            }
        }

        // Bare color code only (or unique number) — low confidence unless unique
        if (preg_match('/^\d{1,8}$/u', $normalized) && isset($index['colorCodes'][$normalized])) {
            $hits = $index['colorCodes'][$normalized];
            $uniqueByColor = [];
            foreach ($hits as $hit) {
                $cid = (int) ($hit->color_id ?? 0);
                if (! isset($uniqueByColor[$cid])) {
                    $uniqueByColor[$cid] = $hit;
                } else {
                    $uniqueByColor[$cid] = $this->preferRollProduct($uniqueByColor[$cid], $hit);
                }
            }
            $unique = array_values($uniqueByColor);
            if (count($unique) === 1) {
                return [
                    'product' => $unique[0],
                    'confidence' => 'low',
                    'warning' => 'Matched by color code only — confirm collection/product',
                ];
            }

            if ($collectionHint !== '') {
                $hintNorm = $this->codes->normalizeCode($collectionHint);
                foreach ($unique as $hit) {
                    $collectionName = '';
                    $color = $hit->color;
                    if ($color instanceof Color) {
                        $collection = $color->collection;
                        if ($collection instanceof ProductCollection) {
                            $collectionName = (string) $collection->name;
                        }
                    }

                    $col = $this->codes->normalizeCode($collectionName);
                    if ($col === $hintNorm) {
                        return [
                            'product' => $hit,
                            'confidence' => $this->worseConfidence('high', $confidence),
                            'warning' => $confidence === 'high' ? '' : $this->softCollectionWarning($collectionHint, $confidence),
                        ];
                    }
                }
            }
        }

        return [
            'product' => null,
            'confidence' => 'none',
            'warning' => 'Not matched',
        ];
    }

    /**
     * When the same colour exists as 30 m and 25 m rolls, prefer 30 m first
     * (clear remaining 30 m stock). Fall back to in-stock 25 m, then any 30 m.
     */
    protected function preferRollProduct(Product $current, Product $candidate): Product
    {
        $score = static function (Product $product): array {
            $size = $product->sizeMeters() ?? 0.0;
            $stock = max(0, (int) $product->current_amount);
            $is30 = abs($size - 30.0) < 0.01;
            $hasStock = $stock > 0;

            return [
                $is30 && $hasStock ? 2 : ($hasStock ? 1 : 0),
                $is30 ? 1 : 0,
                $stock,
                $size,
            ];
        };

        return $score($candidate) > $score($current) ? $candidate : $current;
    }

    protected function softCollectionWarning(string $hint, string $confidence): string
    {
        if ($hint === '' || $confidence === 'high') {
            return '';
        }

        return $confidence === 'low'
            ? 'Weak collection match — confirm'
            : 'Soft collection match — confirm';
    }

    protected function worseConfidence(string $a, string $b): string
    {
        $rank = ['none' => 0, 'low' => 1, 'medium' => 2, 'high' => 3];

        return ($rank[$a] ?? 3) <= ($rank[$b] ?? 3) ? $a : $b;
    }
}

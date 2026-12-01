<?php

namespace App\Services;

use App\Models\CustomerShippingAddress;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Darbai6ShippingAddressImporter
{
    /**
     * Import from a Darbai_6.html dump or a JSON address-book snapshot.
     *
     * @return array{matched: int, addresses_created: int, addresses_skipped: int, unmatched: list<string>}
     */
    public function import(string $path): array
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        $rows = $extension === 'json'
            ? $this->loadRowsFromJson($path)
            : $this->parseAddressBook($path);

        return $this->importRows($rows);
    }

    /**
     * @param  list<array{company_name: string, company_code: ?string, company_vat: ?string, address: string, email: ?string, phone: ?string, source: string}>  $rows
     * @return array{matched: int, addresses_created: int, addresses_skipped: int, unmatched: list<string>}
     */
    public function importRows(array $rows): array
    {
        $matched = 0;
        $created = 0;
        $skipped = 0;
        $unmatched = [];

        DB::transaction(function () use ($rows, &$matched, &$created, &$skipped, &$unmatched): void {
            $customers = User::query()
                ->role(User::ROLE_CUSTOMER)
                ->get(['id', 'company_name', 'company_code', 'company_vat', 'email', 'phone']);

            $index = [];
            foreach ($customers as $customer) {
                foreach ($this->matchKeys($customer->company_name, $customer->company_code, $customer->company_vat) as $key) {
                    $index[$key] ??= [];
                    $index[$key][] = $customer;
                }
            }

            /** @var array<int, list<array{company_name: string, company_code: ?string, company_vat: ?string, address: string, email: ?string, phone: ?string, source: string}>> $byUser */
            $byUser = [];

            foreach ($rows as $row) {
                $customer = $this->findCustomer($row, $index);
                if ($customer === null) {
                    $unmatched[] = $row['company_name'].' ['.$row['source'].']';

                    continue;
                }

                $matched++;
                $byUser[$customer->id][] = $row;
            }

            foreach ($byUser as $userId => $addresses) {
                $unique = [];
                foreach ($addresses as $row) {
                    $norm = $this->normalizeAddress($row['address']);
                    if ($norm === '') {
                        continue;
                    }
                    // Prefer keeping first seen; same address from Futura+Karmman collapses to one.
                    if (isset($unique[$norm])) {
                        $skipped++;

                        continue;
                    }
                    $unique[$norm] = $row;
                }

                $existingNorms = CustomerShippingAddress::query()
                    ->where('user_id', $userId)
                    ->get()
                    ->mapWithKeys(fn (CustomerShippingAddress $a): array => [$this->normalizeAddress($a->address) => true])
                    ->all();

                $hadAny = $existingNorms !== [];
                $isFirstNew = ! $hadAny;

                foreach ($unique as $norm => $row) {
                    if (isset($existingNorms[$norm])) {
                        $skipped++;

                        continue;
                    }

                    CustomerShippingAddress::query()->create([
                        'user_id' => $userId,
                        'label' => $row['source'] === 'karmman' ? 'Karmman' : ($row['source'] === 'futura' ? 'Futura' : null),
                        'company_name' => $row['company_name'],
                        'company_code' => $row['company_code'],
                        'company_vat' => $row['company_vat'],
                        'address' => $row['address'],
                        'email' => $row['email'],
                        'phone' => $row['phone'],
                        'source' => $row['source'],
                        'is_default' => $isFirstNew,
                    ]);

                    $isFirstNew = false;
                    $created++;
                }
            }
        });

        $unmatched = array_values(array_unique($unmatched));

        return [
            'matched' => $matched,
            'addresses_created' => $created,
            'addresses_skipped' => $skipped,
            'unmatched' => $unmatched,
        ];
    }

    /**
     * @param  array{company_name: string, company_code: ?string, company_vat: ?string, address: string, email: ?string, phone: ?string, source: string}  $row
     * @param  array<string, list<User>>  $index
     */
    protected function findCustomer(array $row, array $index): ?User
    {
        foreach ($this->matchKeys($row['company_name'], $row['company_code'], $row['company_vat']) as $key) {
            if (! empty($index[$key][0])) {
                return $index[$key][0];
            }
        }

        // Fuzzy fallback for near-identical names (typos like Biskinis/Bikinis).
        $needle = $this->normalizeCompanyName($row['company_name']);
        if ($needle === '' || strlen($needle) < 5) {
            return null;
        }

        $best = null;
        $bestPct = 0.0;
        $ties = 0;
        foreach ($index as $key => $users) {
            if (! str_starts_with($key, 'name:')) {
                continue;
            }
            $candidate = substr($key, 5);
            similar_text($needle, $candidate, $pct);
            if ($pct > $bestPct) {
                $bestPct = $pct;
                $best = $users[0] ?? null;
                $ties = 1;
            } elseif (abs($pct - $bestPct) < 0.01) {
                $ties++;
            }
        }

        if ($best !== null && $bestPct >= 92.0 && $ties === 1) {
            return $best;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    protected function matchKeys(?string $companyName, ?string $companyCode, ?string $companyVat): array
    {
        $keys = [];

        $vat = $this->normalizeCode($companyVat);
        if ($vat !== '') {
            $keys[] = 'vat:'.$vat;
        }

        $code = $this->normalizeCode($companyCode);
        if ($code !== '') {
            $keys[] = 'code:'.$code;
        }

        $name = $this->normalizeCompanyName($companyName);
        if ($name !== '') {
            $keys[] = 'name:'.$name;
        }

        return $keys;
    }

    public function normalizeCompanyName(?string $name): string
    {
        $value = Str::upper(trim((string) $name));
        $value = str_replace(['"', '„', '"', "'", '«', '»', '&'], ['', '', '', '', '', '', 'AND'], $value);
        $value = preg_replace(
            '/\b(UAB|MB|AB|SIA|KFT|S\.?R\.?O\.?|SRL|S\.?\s*R\.?\s*L\.?|D\.?O\.?O\.?|OY|AS|SA|SAS|LDA|LTD|LLC|GMBH|BV|NV|PLC|INC|CO|COMPANY)\b/u',
            '',
            $value,
        ) ?? $value;
        $value = preg_replace('/[^A-Z0-9]+/u', '', $value) ?? $value;

        return $value;
    }

    protected function normalizeCode(?string $value): string
    {
        return Str::upper(preg_replace('/\s+/', '', trim((string) $value)) ?? '');
    }

    public function normalizeAddress(string $address): string
    {
        $value = Str::upper(trim($address));
        $value = $this->stripDiacritics($value);
        $value = preg_replace(
            '/,?\s*\b(LIETUVA|LITHUANIA|LATVIA|LATVIJA|ESTONIA|EESTI|POLAND|POLSKA|FINLAND|SUOMI|SWEDEN|SVERIGE|CZECH REPUBLIC|CZECHIA|SLOVAKIA|SLOVENSKO|CROATIA|HRVATSKA|ITALY|ITALIA|GREECE|IRELAND|PORTUGAL|ROMANIA|ROMANIA|HUNGARY|MAGYARORSZAG)\b\.?$/u',
            '',
            $value,
        ) ?? $value;
        $value = preg_replace('/[^A-Z0-9]+/u', '', $value) ?? $value;

        return $value;
    }

    /**
     * @return list<array{company_name: string, company_code: ?string, company_vat: ?string, address: string, email: ?string, phone: ?string, source: string}>
     */
    public function loadRowsFromJson(string $jsonPath): array
    {
        if (! is_file($jsonPath)) {
            throw new \RuntimeException('Cannot read: '.$jsonPath);
        }

        /** @var mixed $decoded */
        $decoded = json_decode((string) file_get_contents($jsonPath), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new \RuntimeException('Invalid Darbai_6 Adresai JSON.');
        }

        // Allow either a bare list or { "rows": [...] }.
        $rows = array_is_list($decoded) ? $decoded : ($decoded['rows'] ?? null);
        if (! is_array($rows)) {
            throw new \RuntimeException('Darbai_6 Adresai JSON must be a list of rows.');
        }

        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $company = trim((string) ($row['company_name'] ?? ''));
            $address = trim((string) ($row['address'] ?? ''));
            if ($company === '' || $address === '') {
                continue;
            }

            $out[] = [
                'company_name' => $company,
                'company_code' => filled($row['company_code'] ?? null) ? trim((string) $row['company_code']) : null,
                'company_vat' => filled($row['company_vat'] ?? null) ? trim((string) $row['company_vat']) : null,
                'address' => $address,
                'email' => filled($row['email'] ?? null) ? trim((string) $row['email']) : null,
                'phone' => filled($row['phone'] ?? null) ? trim((string) $row['phone']) : null,
                'source' => filled($row['source'] ?? null) ? trim((string) $row['source']) : 'darbai6',
            ];
        }

        return $out;
    }

    /**
     * @return list<array{company_name: string, company_code: ?string, company_vat: ?string, address: string, email: ?string, phone: ?string, source: string}>
     */
    public function parseAddressBook(string $htmlPath): array
    {
        $html = file_get_contents($htmlPath);
        if ($html === false) {
            throw new \RuntimeException('Cannot read: '.$htmlPath);
        }

        $start = strpos($html, '{"ts":');
        if ($start === false) {
            throw new \RuntimeException('Darbai_6 data blob not found.');
        }

        $depth = 0;
        $end = null;
        $length = strlen($html);
        for ($i = $start; $i < $length; $i++) {
            $c = $html[$i];
            if ($c === '{') {
                $depth++;
            } elseif ($c === '}') {
                $depth--;
                if ($depth === 0) {
                    $end = $i + 1;
                    break;
                }
            }
        }

        if ($end === null) {
            throw new \RuntimeException('Could not parse Darbai_6 JSON blob.');
        }

        /** @var array{tabs: list<array{name: string, sections?: list<array{title?: string, cols?: list<string>, items?: list<list<mixed>>}>}>} $data */
        $data = json_decode(substr($html, $start, $end - $start), true, 512, JSON_THROW_ON_ERROR);

        $tab = collect($data['tabs'] ?? [])->first(
            fn (array $tab): bool => ($tab['name'] ?? '') === 'Adresai'
        );

        if (! is_array($tab)) {
            throw new \RuntimeException('Tab „Adresai“ not found in Darbai_6.');
        }

        $out = [];
        foreach ($tab['sections'] ?? [] as $section) {
            $title = (string) ($section['title'] ?? '');
            $source = str_contains(Str::lower($title), 'futura') ? 'futura' : 'karmman';
            $cols = array_map(
                static fn ($c): string => Str::upper(trim((string) $c)),
                is_array($section['cols'] ?? null) ? $section['cols'] : [],
            );

            $map = [
                'company_name' => $this->colIndex($cols, ['ĮMONĖ', 'IMONE', 'COMPANY']),
                'company_code' => $this->colIndex($cols, ['ĮMONĖS KODAS', 'IMONES KODAS', 'COMPANY CODE']),
                'company_vat' => $this->colIndex($cols, ['PVM KODAS', 'VAT']),
                'address' => $this->colIndex($cols, ['ADRESAS', 'ADDRESS']),
                'email' => $this->colIndex($cols, ['EL. PAŠTAS', 'EL. PASTAS', 'EMAIL']),
                'phone' => $this->colIndex($cols, ['TELEFONAS', 'PHONE']),
            ];

            foreach ($section['items'] ?? [] as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $company = trim((string) ($item[$map['company_name']] ?? ''));
                $address = trim((string) ($item[$map['address']] ?? ''));
                if ($company === '' || $address === '') {
                    continue;
                }

                $emailRaw = trim((string) ($item[$map['email']] ?? ''));
                $emails = [];
                if ($emailRaw !== '' && preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $emailRaw, $m)) {
                    $emails = array_values(array_unique(array_map(Str::lower(...), $m[0])));
                }

                $out[] = [
                    'company_name' => $company,
                    'company_code' => filled($item[$map['company_code']] ?? null) ? trim((string) $item[$map['company_code']]) : null,
                    'company_vat' => filled($item[$map['company_vat']] ?? null) ? trim((string) $item[$map['company_vat']]) : null,
                    'address' => $address,
                    'email' => $emails[0] ?? null,
                    'phone' => filled($item[$map['phone']] ?? null) ? trim((string) $item[$map['phone']]) : null,
                    'source' => $source,
                ];
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $cols
     * @param  list<string>  $candidates
     */
    protected function colIndex(array $cols, array $candidates): int
    {
        foreach ($candidates as $candidate) {
            $needle = Str::upper($this->stripDiacritics($candidate));
            foreach ($cols as $i => $col) {
                if (Str::upper($this->stripDiacritics($col)) === $needle) {
                    return $i;
                }
            }
        }

        return 0;
    }

    protected function stripDiacritics(string $value): string
    {
        $map = [
            'Ą' => 'A', 'Č' => 'C', 'Ę' => 'E', 'Ė' => 'E', 'Į' => 'I', 'Š' => 'S', 'Ų' => 'U', 'Ū' => 'U', 'Ž' => 'Z',
            'ą' => 'a', 'č' => 'c', 'ę' => 'e', 'ė' => 'e', 'į' => 'i', 'š' => 's', 'ų' => 'u', 'ū' => 'u', 'ž' => 'z',
        ];

        return strtr($value, $map);
    }
}

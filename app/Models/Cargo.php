<?php

namespace App\Models;

use App\Enums\CargoStatus;
use Database\Factories\CargoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\HtmlString;

class Cargo extends Model
{
    /** @use HasFactory<CargoFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'supplier_id',
        'tracking',
        'tracking_number',
        'date_shipped',
        'estimated_arrival',
        'actual_date',
        'status',
        'email_sent_at',
        'import_tax_id',
        'shipping_cost',
        'additional_cost',
        'customs_contact_id',
        'customs_invoice_file_name',
        'customs_invoice_sharepoint_web_url',
        'customs_invoice_sharepoint_item_id',
        'customs_invoice_sharepoint_path',
        'customs_documents',
        'related_documents',
        'customs_email_sent_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date_shipped' => 'date',
            'estimated_arrival' => 'date',
            'actual_date' => 'date',
            'status' => CargoStatus::class,
            'email_sent_at' => 'datetime',
            'shipping_cost' => 'decimal:2',
            'additional_cost' => 'decimal:2',
            'customs_documents' => 'array',
            'related_documents' => 'array',
            'customs_email_sent_at' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function importTax(): BelongsTo
    {
        return $this->belongsTo(ImportTax::class);
    }

    public function customsContact(): BelongsTo
    {
        return $this->belongsTo(CustomsContact::class);
    }

    /**
     * @return HasMany<CargoItem, $this>
     */
    public function cargoItems(): HasMany
    {
        return $this->hasMany(CargoItem::class);
    }

    public function importTaxPayment(): HasOne
    {
        return $this->hasOne(ImportTaxPayment::class);
    }

    public function hasCustomsInvoice(): bool
    {
        return filled($this->customs_invoice_sharepoint_path)
            || filled($this->customs_invoice_sharepoint_web_url)
            || filled($this->customs_invoice_sharepoint_item_id);
    }

    public function hasCustomsDocuments(): bool
    {
        return $this->customsDocumentsList() !== [];
    }

    /**
     * @return list<array{name: string, path: ?string, item_id: ?string, web_url: ?string, original_name: string, uploaded_at?: string}>
     */
    public function customsDocumentsList(): array
    {
        $rows = $this->customs_documents;
        if (! is_array($rows) || $rows === []) {
            return [];
        }

        $docs = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            if (! filled($row['web_url'] ?? null) && ! filled($row['path'] ?? null) && ! filled($row['item_id'] ?? null)) {
                continue;
            }

            $docs[] = [
                'name' => (string) ($row['name'] ?? $row['original_name'] ?? 'document'),
                'original_name' => (string) ($row['original_name'] ?? $row['name'] ?? 'document'),
                'path' => filled($row['path'] ?? null) ? (string) $row['path'] : null,
                'item_id' => filled($row['item_id'] ?? null) ? (string) $row['item_id'] : null,
                'web_url' => filled($row['web_url'] ?? null) ? (string) $row['web_url'] : null,
                'uploaded_at' => filled($row['uploaded_at'] ?? null) ? (string) $row['uploaded_at'] : null,
            ];
        }

        return $docs;
    }

    public function customsDocumentsListHtml(): HtmlString
    {
        $docs = $this->customsDocumentsList();

        if ($docs === []) {
            return new HtmlString('<p class="text-sm text-gray-500 dark:text-gray-400">No customs documents on SharePoint yet.</p>');
        }

        $items = [];

        foreach ($docs as $doc) {
            $label = e((string) ($doc['original_name'] ?? $doc['name'] ?? 'Document'));
            $url = $doc['web_url'] ?? null;

            if (filled($url)) {
                $items[] = '<li class="text-sm"><a href="'.e((string) $url).'" target="_blank" rel="noopener" class="text-primary-600 underline">'.$label.'</a></li>';
            } else {
                $items[] = '<li class="text-sm">'.$label.'</li>';
            }
        }

        return new HtmlString('<ul class="list-disc space-y-1 pl-5">'.implode('', $items).'</ul>');
    }

    public function hasRelatedDocuments(): bool
    {
        return $this->relatedDocumentsList() !== [];
    }

    public function allowsLineEdit(): bool
    {
        return CargoStatus::tryFromMixed($this->status)?->allowsLineEdit() ?? false;
    }

    /**
     * Manual SharePoint (or other) links kept on the warehouse order.
     *
     * @return list<array{label: string, web_url: string}>
     */
    public function relatedDocumentsList(): array
    {
        $rows = $this->related_documents;
        if (! is_array($rows) || $rows === []) {
            return [];
        }

        $docs = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $url = self::normalizeDocumentUrl($row['web_url'] ?? null);
            if ($url === null) {
                continue;
            }

            $label = trim((string) ($row['label'] ?? $row['name'] ?? $row['original_name'] ?? ''));
            if ($label === '') {
                $label = 'Document';
            }

            $docs[] = [
                'label' => $label,
                'web_url' => $url,
            ];
        }

        return $docs;
    }

    public function relatedDocumentsListHtml(bool $emptyMessage = true): HtmlString
    {
        $docs = $this->relatedDocumentsList();

        if ($docs === []) {
            if (! $emptyMessage) {
                return new HtmlString('');
            }

            return new HtmlString('<p class="text-sm text-gray-500 dark:text-gray-400">No related document links yet.</p>');
        }

        $items = [];

        foreach ($docs as $doc) {
            $items[] = '<li class="text-sm"><a href="'.e($doc['web_url']).'" target="_blank" rel="noopener" class="text-primary-600 underline">'.e($doc['label']).'</a></li>';
        }

        return new HtmlString('<ul class="list-disc space-y-1 pl-5">'.implode('', $items).'</ul>');
    }

    /**
     * Compact inline links for table cells (no empty message).
     */
    public function relatedDocumentsInlineHtml(): HtmlString
    {
        $docs = $this->relatedDocumentsList();

        if ($docs === []) {
            return new HtmlString('<span class="text-gray-400">—</span>');
        }

        $parts = [];

        foreach ($docs as $doc) {
            $parts[] = '<a href="'.e($doc['web_url']).'" target="_blank" rel="noopener" class="text-primary-600 underline">'.e($doc['label']).'</a>';
        }

        return new HtmlString(implode('<span class="text-gray-400"> · </span>', $parts));
    }

    /**
     * @param  mixed  $documents
     * @return list<array{label: string, web_url: string}>|null
     */
    public static function normalizeRelatedDocuments(mixed $documents): ?array
    {
        if (! is_array($documents)) {
            return null;
        }

        $clean = [];

        foreach ($documents as $row) {
            if (! is_array($row)) {
                continue;
            }

            $url = self::normalizeDocumentUrl($row['web_url'] ?? null);
            if ($url === null) {
                continue;
            }

            $label = trim((string) ($row['label'] ?? $row['name'] ?? $row['original_name'] ?? ''));
            if ($label === '') {
                $label = 'Document';
            }

            $clean[] = [
                'label' => $label,
                'web_url' => $url,
            ];
        }

        return $clean === [] ? null : $clean;
    }

    public static function normalizeDocumentUrl(mixed $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }

        $url = trim($url);

        if ($url === '') {
            return null;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        if (! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return null;
        }

        return $url;
    }
}

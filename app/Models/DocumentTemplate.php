<?php

namespace App\Models;

use App\Services\DocumentTemplateRenderer;
use App\Support\DocumentTemplateCatalog;
use App\Support\PdfBilingual;
use Illuminate\Database\Eloquent\Model;

class DocumentTemplate extends Model
{
    public const KEY_LEAVE_REQUEST_PRASYMAS = 'leave_request_prasymas';

    public const KEY_LEAVE_REQUEST_ISAKYMAS = 'leave_request_isakymas';

    public const KEY_EMPLOYEE_CONTRACT = 'employee_contract';

    public const KEY_EMPLOYEE_CONTRACT_TERMINATION = 'employee_contract_termination';

    public const KEY_LEAVE_PAYMENT_VDU = 'leave_payment_vdu_calculation';

    public const KEY_EMPLOYEE_BONUS_ISAKYMAS = 'employee_bonus_isakymas';

    public const KEY_SHAREHOLDER_BONUS_SPRENDIMAS = 'shareholder_bonus_sprendimas';

    public const KEY_EMPLOYEE_PAYSLIP = 'employee_payslip';

    public const KEY_EMPLOYEE_PAYMENT_REPORT = 'employee_payment_report';

    public const KEY_PAYROLL_ACCRUAL_JOURNAL = 'payroll_accrual_journal';

    public const KEY_BUSINESS_TRIP_ORDER = 'business_trip_order';

    public const KEY_WORK_TIME_TIMESHEET = 'work_time_timesheet';

    public const KEY_DIVIDEND_PAYMENT_REPORT = 'dividend_payment_report';

    public const KEY_REPORT_PDF_COMMON = 'report_pdf_common';

    public const KEY_SALES_INVOICE = 'sales_invoice';

    public const KEY_WRITE_OFF_DOCUMENT = 'write_off_document';

    public const KEY_BANK_STATEMENT_MISSING_DOCUMENTS = 'bank_statement_missing_documents';

    public const KEY_SAM_DECLARATION = 'sam_declaration';

    public const KEY_GPM313_DECLARATION = 'gpm313_declaration';

    public const KEY_GPM312_DECLARATION = 'gpm312_declaration';

    public const KEY_FR0564_DECLARATION = 'fr0564_declaration';

    public const KEY_FR0600_DECLARATION = 'fr0600_declaration';

    public const KEY_PVM_REPORT = 'pvm_report';

    public const KEY_BALANCE_REPORT = 'balance_report';

    public const KEY_PROFIT_LOSS_STATEMENT = 'profit_loss_statement';

    public const KEY_TURNOVER_SHEET = 'turnover_sheet';

    public const KEY_DEBIT_CREDIT_REPORT = 'debit_credit_report';

    public const KEY_PACKING_REPORT = 'packing_report';

    public const KEY_REFUND_REQUEST_PRASYMAS = 'refund_request_prasymas';

    public const KEY_BRANDED_DOCUMENT = 'branded_document';

    public const KEY_DOCUMENT_APPROVAL_CERTIFICATE = 'document_approval_certificate';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'key',
        'name',
        'category',
        'description',
        'fields',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fields' => 'array',
        ];
    }

    public static function findByKey(string $key): ?self
    {
        return self::query()->where('key', $key)->first();
    }

    /**
     * @return array<string, string>
     */
    public function fieldMap(): array
    {
        $fields = $this->fields;

        if (! is_array($fields)) {
            return [];
        }

        $out = [];
        foreach ($fields as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $out[$name] = (string) $value;
            }
        }

        return $out;
    }

    public function field(string $name, string $default = ''): string
    {
        $fields = $this->fieldMap();

        return array_key_exists($name, $fields) ? (string) $fields[$name] : $default;
    }

    /**
     * Resolve one template field with optional placeholders.
     *
     * @param  array<string, scalar|null>  $vars
     */
    public static function text(string $key, string $field, array $vars = [], string $default = ''): string
    {
        return DocumentTemplateRenderer::field(self::findByKey($key), $field, $vars, $default);
    }

    /**
     * Resolve LT and EN dictionaries from `{field}_lt` / `{field}_en` template fields.
     *
     * @param  array<string, string>  $defaultsLt
     * @param  array<string, string>  $defaultsEn
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    public static function languageDictionaries(string $key, array $defaultsLt, array $defaultsEn): array
    {
        $template = self::findByKey($key);
        $lt = [];
        $en = [];

        foreach ($defaultsLt as $field => $defaultLt) {
            $lt[$field] = DocumentTemplateRenderer::field($template, $field.'_lt', [], $defaultLt);
            $en[$field] = DocumentTemplateRenderer::field(
                $template,
                $field.'_en',
                [],
                $defaultsEn[$field] ?? $defaultLt,
            );
        }

        return [$lt, $en];
    }

    /**
     * Build bilingual `$t` labels from `{field}_lt` / `{field}_en` template fields.
     *
     * @param  array<string, string>  $defaultsLt
     * @param  array<string, string>  $defaultsEn
     * @return array<string, string>
     */
    public static function bilingualLabels(string $key, array $defaultsLt, array $defaultsEn): array
    {
        [$lt, $en] = self::languageDictionaries($key, $defaultsLt, $defaultsEn);

        return PdfBilingual::merge($lt, $en);
    }

    /**
     * Ensure catalog templates exist (idempotent).
     */
    public static function syncFromCatalog(): void
    {
        foreach (DocumentTemplateCatalog::definitions() as $key => $def) {
            $category = (string) ($def['category'] ?? 'employee');
            $existing = self::query()->where('key', $key)->first();

            if ($existing instanceof self) {
                // Keep admin edits; only fill missing field keys from catalog.
                $merged = $existing->fieldMap();
                foreach ($def['fields'] as $field => $value) {
                    if (! array_key_exists($field, $merged)) {
                        $merged[$field] = $value;
                    }
                }
                $existing->forceFill([
                    'name' => $def['name'],
                    'description' => $def['description'],
                    'category' => $category,
                    'fields' => $merged,
                ])->save();

                continue;
            }

            self::query()->create([
                'key' => $key,
                'name' => $def['name'],
                'category' => $category,
                'description' => $def['description'],
                'fields' => $def['fields'],
            ]);
        }
    }
}

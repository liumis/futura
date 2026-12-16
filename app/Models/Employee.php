<?php

namespace App\Models;

use App\Enums\EmployeeNpdType;
use App\Enums\EmployeeStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\HtmlString;

class Employee extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'surname',
        'birthdate',
        'position',
        'position_en',
        'bank_account',
        'contract_signed_date',
        'contract_start_date',
        'contract_end_date',
        'phone',
        'address',
        'email',
        'company_email',
        'status',
        'user_id',
        'working_time_percentage',
        'shareholder_percentage',
        'is_general_manager',
        'npd_type',
        'second_pillar_enrolled',
        'second_pillar_rate',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birthdate' => 'date',
            'contract_signed_date' => 'date',
            'contract_start_date' => 'date',
            'contract_end_date' => 'date',
            'status' => EmployeeStatus::class,
            'working_time_percentage' => 'decimal:2',
            'shareholder_percentage' => 'decimal:2',
            'is_general_manager' => 'boolean',
            'npd_type' => EmployeeNpdType::class,
            'second_pillar_enrolled' => 'boolean',
            'second_pillar_rate' => 'decimal:4',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function requestDocuments(): BelongsToMany
    {
        return $this->belongsToMany(Document::class, 'employee_documents')
            ->withPivot('kind')
            ->withTimestamps()
            ->orderBy('employee_documents.id');
    }

    public function requestDocumentsHtml(): HtmlString
    {
        $items = '';
        foreach ($this->requestDocuments()->orderByRaw("case employee_documents.kind when 'employment' then 0 when 'salary' then 1 when 'npd' then 2 else 9 end")->get() as $document) {
            if (! $document instanceof Document) {
                continue;
            }

            $url = $document->displayFileUrl() ?: $document->sharepoint_web_url;
            $label = e($document->name ?: 'Request');
            $items .= filled($url)
                ? '<li><a href="'.e($url).'" target="_blank" rel="noopener" class="text-primary-600 underline">'.$label.'</a></li>'
                : '<li>'.$label.'</li>';
        }

        if ($items === '') {
            return new HtmlString('');
        }

        return new HtmlString('<ul class="list-disc space-y-1 pl-5 text-sm">'.$items.'</ul>');
    }

    public function isActive(): bool
    {
        return ($this->status ?? EmployeeStatus::Active) === EmployeeStatus::Active;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', EmployeeStatus::Active);
    }

    public function fullName(): string
    {
        return trim($this->name.' '.$this->surname);
    }

    /**
     * Lithuanian position (contracts / LT PDFs).
     */
    public function positionLt(): ?string
    {
        $value = trim((string) ($this->position ?? ''));

        return $value !== '' ? $value : null;
    }

    /**
     * English position.
     */
    public function positionEn(): ?string
    {
        $value = trim((string) ($this->position_en ?? ''));

        return $value !== '' ? $value : null;
    }

    /**
     * Bilingual label for lists: "Direktorius / Director".
     */
    public function positionLabel(): ?string
    {
        $lt = $this->positionLt();
        $en = $this->positionEn();

        if ($lt !== null && $en !== null) {
            if (mb_strtolower($lt) === mb_strtolower($en)) {
                return $lt;
            }

            return $lt.' / '.$en;
        }

        return $lt ?? $en;
    }

    public function workSchedules(): HasMany
    {
        return $this->hasMany(WorkSchedule::class);
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function overtimeRequests(): HasMany
    {
        return $this->hasMany(OvertimeRequest::class);
    }

    public function businessTripRequests(): HasMany
    {
        return $this->hasMany(BusinessTripRequest::class);
    }

    public function employeeContracts(): HasMany
    {
        return $this->hasMany(EmployeeContract::class);
    }

    public function latestTerminatedContract(): ?EmployeeContract
    {
        $this->loadMissing(['employeeContracts.terminationDocument']);

        return $this->employeeContracts
            ->filter(fn (EmployeeContract $contract): bool => $contract->isTerminated())
            ->sortByDesc(fn (EmployeeContract $contract): string => sprintf(
                '%s-%020d',
                $contract->termination_date?->toDateString() ?? '0000-00-00',
                (int) $contract->getKey(),
            ))
            ->first();
    }

    public function recordedUnusedLeaveContract(): ?EmployeeContract
    {
        $contract = $this->employeeContracts()
            ->whereNotNull('unused_annual_leave_days')
            ->orderByDesc('termination_date')
            ->orderByDesc('id')
            ->first();

        return $contract instanceof EmployeeContract ? $contract : null;
    }

    public function displayedTerminationDate(): ?string
    {
        return $this->latestTerminatedContract()?->termination_date?->toDateString()
            ?? $this->contract_end_date?->toDateString();
    }

    public function displayedTerminationDocument(): ?Document
    {
        return $this->latestTerminatedContract()?->terminationDocument;
    }

    public function displayedTerminationDocumentUrl(): ?string
    {
        $document = $this->displayedTerminationDocument();
        if ($document === null) {
            return null;
        }

        foreach ($document->attachedFileLinks() as $file) {
            if (filled($file['url'] ?? null)) {
                return (string) $file['url'];
            }
        }

        return $document->displayFileUrl();
    }

    public function endableContract(): ?EmployeeContract
    {
        $this->loadMissing(['employeeContracts.terminationDocument']);

        return $this->employeeContracts
            ->sortByDesc(fn (EmployeeContract $contract): string => sprintf(
                '%s-%020d',
                $contract->effective_date_from?->toDateString() ?? '0000-00-00',
                (int) $contract->getKey(),
            ))
            ->first(fn (EmployeeContract $contract): bool => $contract->canEnd());
    }

    public function oneTimePayments(): HasMany
    {
        return $this->hasMany(EmployeeOneTimePayment::class);
    }

    public function monthlyPayments(): HasMany
    {
        return $this->hasMany(EmployeeMonthlyPayment::class);
    }

    /**
     * @return HasMany<EmployeeChild, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(EmployeeChild::class)->orderBy('birthdate');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $birthdate
 */
class EmployeeChild extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'employee_id',
        'birthdate',
        'has_disability',
        'birth_certificate_document_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birthdate' => 'date',
            'has_disability' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo<Document, $this>
     */
    public function birthCertificateDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'birth_certificate_document_id');
    }
}

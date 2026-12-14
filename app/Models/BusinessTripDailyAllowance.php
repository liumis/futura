<?php

namespace App\Models;

use App\Support\PdfBilingual;
use Illuminate\Database\Eloquent\Model;

class BusinessTripDailyAllowance extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'list_number',
        'sort_order',
        'country',
        'country_en',
        'daily_rate',
    ];

    public function bilingualCountry(): string
    {
        $lt = (string) $this->country;
        $en = trim((string) $this->country_en);

        return $en !== '' && $en !== $lt ? PdfBilingual::pair($lt, $en) : $lt;
    }

    protected function casts(): array
    {
        return [
            'list_number' => 'integer',
            'sort_order' => 'integer',
            'daily_rate' => 'decimal:2',
        ];
    }
}

<?php

namespace App\Filament\Admin\Resources\RegularPayments\Pages;

use App\Filament\Admin\Resources\RegularPayments\RegularPaymentResource;
use Filament\Resources\Pages\CreateRecord;

class CreateRegularPayment extends CreateRecord
{
    protected static string $resource = RegularPaymentResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by'] = auth()->id();

        if (! (bool) ($data['fixed_price'] ?? false)) {
            $data['amount'] = null;
        }

        return $data;
    }
}

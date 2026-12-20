<?php

namespace App\Filament\Admin\Resources\RegularPayments\Pages;

use App\Filament\Admin\Resources\Pages\EditRecord;
use App\Filament\Admin\Resources\RegularPayments\RegularPaymentResource;

class EditRegularPayment extends EditRecord
{
    protected static string $resource = RegularPaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            RegularPaymentResource::recordPeriodAction(),
            ...parent::getHeaderActions(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (! (bool) ($data['fixed_price'] ?? false)) {
            $data['amount'] = null;
        }

        return $data;
    }
}

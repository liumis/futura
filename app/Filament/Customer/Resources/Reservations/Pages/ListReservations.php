<?php

namespace App\Filament\Customer\Resources\Reservations\Pages;

use App\Filament\Customer\Resources\Reservations\ReservationResource;
use Filament\Resources\Pages\ListRecords;

class ListReservations extends ListRecords
{
    protected static string $resource = ReservationResource::class;
}

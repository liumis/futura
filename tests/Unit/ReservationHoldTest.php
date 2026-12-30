<?php

namespace Tests\Unit;

use App\Enums\ReservationStatus;
use App\Models\Product;
use App\Models\Reservation;
use App\Models\User;
use App\Services\ReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReservationHoldTest extends TestCase
{
    use RefreshDatabase;

    public function test_ready_reservation_expires_seven_calendar_days_later_including_weekend(): void
    {
        Carbon::setTestNow('2026-12-18 14:00:00');

        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create();
        $customer->assignRole(User::ROLE_CUSTOMER);
        $product = Product::factory()->create(['current_amount' => 4]);

        $reservation = app(ReservationService::class)->createForUser($customer, [$product->id => 2]);

        $this->assertSame(ReservationStatus::Ready, $reservation->status);
        $this->assertNotNull($reservation->expires_at);
        $this->assertSame('2026-12-25 14:00:00', $reservation->getRawOriginal('expires_at'));
        $this->assertSame(
            '2026-12-25 16:00:00',
            $reservation->expires_at->timezone('Europe/Vilnius')->format('Y-m-d H:i:s'),
        );

        Carbon::setTestNow();
    }

    public function test_reserved_until_label_counts_calendar_time_over_the_weekend(): void
    {
        Carbon::setTestNow('2026-12-19 10:00:00');

        $reservation = Reservation::factory()->create([
            'status' => ReservationStatus::Ready,
            'ready_at' => '2026-12-18 14:00:00',
            'expires_at' => '2026-12-25 14:00:00',
        ]);

        $this->assertSame('6 d 4 h', $reservation->reservedUntilLabel());

        Carbon::setTestNow();
    }
}

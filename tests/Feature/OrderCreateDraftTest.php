<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Orders\Pages\CreateOrder;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderCreateDraft;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderCreateDraftTest extends TestCase
{
    use RefreshDatabase;

    private function staffUser(): User
    {
        Role::findOrCreate('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        /** @var User $user */
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    public function test_order_create_draft_persists_quick_order_and_cart_for_user(): void
    {
        $user = $this->staffUser();
        $product = Product::factory()->create();

        Livewire::actingAs($user)
            ->test(CreateOrder::class)
            ->set('quickOrderDraft', [
                'raw_text' => "agnona\n101 - 2",
                'lines' => [
                    [
                        'code' => 'AGNONA101',
                        'amount' => 2,
                        'matched' => true,
                        'product_id' => $product->id,
                    ],
                ],
                'summary' => '1 line',
                'warehouse_comment' => 'handle with care',
                'user_id' => null,
            ])
            ->call('onOrderAmountInputUpdated', $product->id, 2);

        $draft = OrderCreateDraft::forUser($user->fresh());

        $this->assertNotNull($draft);
        $this->assertSame("agnona\n101 - 2", $draft['quick_order']['raw_text']);
        $this->assertSame('handle with care', $draft['quick_order']['warehouse_comment']);
        $this->assertSame(2, $draft['form']['order_amounts'][(string) $product->id]);
    }

    public function test_create_order_page_restores_saved_draft(): void
    {
        $user = $this->staffUser();
        $product = Product::factory()->create();

        OrderCreateDraft::save($user, [
            'form' => [
                'warehouse_comment' => 'from draft',
                'order_amounts' => [(string) $product->id => 3],
                'order_notes' => [],
            ],
            'quick_order' => [
                'raw_text' => 'paste me',
                'lines' => [],
                'summary' => '',
                'warehouse_comment' => '',
                'user_id' => null,
            ],
            'order_cart_open' => true,
        ]);

        Livewire::actingAs($user)
            ->test(CreateOrder::class)
            ->assertSet('data.warehouse_comment', 'from draft')
            ->assertSet('data.order_amounts.'.(string) $product->id, 3)
            ->assertSet('quickOrderDraft.raw_text', 'paste me')
            ->assertSet('orderCreateDraftRestored', true)
            ->assertSet('orderCartOpen', true);
    }

    public function test_clear_draft_action_removes_persisted_draft(): void
    {
        $user = $this->staffUser();
        $product = Product::factory()->create();

        OrderCreateDraft::save($user, [
            'form' => [
                'order_amounts' => [(string) $product->id => 2],
            ],
            'quick_order' => [
                'raw_text' => 'bye',
                'lines' => [],
                'summary' => '',
                'warehouse_comment' => '',
                'user_id' => null,
            ],
            'order_cart_open' => true,
        ]);

        Livewire::actingAs($user)
            ->test(CreateOrder::class)
            ->assertSet('orderCreateDraftRestored', true)
            ->callAction('clearOrderCreateDraft')
            ->assertSet('quickOrderDraft.raw_text', '')
            ->assertSet('orderCreateDraftRestored', false);

        $this->assertNull(OrderCreateDraft::forUser($user->fresh()));
    }
}

<?php

namespace Tests\Unit;

use App\Models\Color;
use App\Models\Collection;
use App\Models\Contact;
use App\Models\Product;
use App\Models\User;
use App\Services\UppercaseNameFixer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UppercaseNameFixerTest extends TestCase
{
    use RefreshDatabase;

    public function test_title_cases_all_caps_with_legal_forms(): void
    {
        $this->assertSame('Calliste', UppercaseNameFixer::titleCase('CALLISTE'));
        $this->assertSame(
            'Tena Tex Trade S.R.O.',
            UppercaseNameFixer::titleCase('TENA TEX TRADE S.R.O.'),
        );
        $this->assertSame(
            'Mystic Eurimpex SRL',
            UppercaseNameFixer::titleCase('MYSTIC EURIMPEX SRL'),
        );
        $this->assertSame(
            'Lauritzon (Oy S.W. Lauritzon & Co AB)',
            UppercaseNameFixer::titleCase('LAURITZON (OY S.W. LAURITZON & CO AB)'),
        );
        $this->assertSame(
            'Svetmar D.O.O.',
            UppercaseNameFixer::titleCase('SVETMAR D.O.O.'),
        );
        $this->assertSame(
            'Asociación De Investigación De La Industria Textil Y Cosmética C.I.F.:G03182870',
            UppercaseNameFixer::titleCase('ASOCIACIÓN DE INVESTIGACIÓN DE LA INDUSTRIA TEXTIL Y COSMÉTICA C.I.F.:G03182870'),
        );
    }

    public function test_leaves_mixed_case_and_codes_alone(): void
    {
        $this->assertFalse(UppercaseNameFixer::isAllUppercase('Vinilas, UAB'));
        $this->assertFalse(UppercaseNameFixer::isAllUppercase('20'));
        $this->assertFalse(UppercaseNameFixer::isAllUppercase(''));
        $this->assertTrue(UppercaseNameFixer::isAllUppercase('CALLISTE'));
    }

    public function test_fixes_colors_products_users_contacts_without_touching_codes(): void
    {
        $collection = Collection::factory()->create();
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_name' => 'CHESTNUT',
            'color_code' => '117',
        ]);
        $product = Product::factory()->catalog()->create([
            'name' => 'WINTER CATALOG SET',
            'product_code' => 'CAT-WINTER-01',
        ]);
        $meterProduct = Product::factory()->create([
            'name' => '30',
            'product_code' => 'AG117-30',
            'color_id' => $color->id,
        ]);
        $user = User::factory()->create([
            'name' => 'ARITEX SRL',
            'surname' => '',
            'company_name' => 'ARITEX SRL',
        ]);
        $contact = Contact::query()->create([
            'company_name' => 'BIKINIS BROS S.A.',
            'company_id' => 'VAT-KEEP-ME',
            'company_address' => 'Athens',
            'company_country' => 'Greece',
        ]);

        $result = UppercaseNameFixer::run(dryRun: false);

        $this->assertGreaterThanOrEqual(4, $result['updated']);

        $color->refresh();
        $product->refresh();
        $meterProduct->refresh();
        $user->refresh();
        $contact->refresh();

        $this->assertSame('Chestnut', $color->color_name);
        $this->assertSame('117', $color->color_code);
        $this->assertSame('Winter Catalog Set', $product->name);
        $this->assertSame('CAT-WINTER-01', $product->product_code);
        $this->assertSame('30', $meterProduct->name);
        $this->assertSame('AG117-30', $meterProduct->product_code);
        $this->assertSame('Aritex SRL', $user->company_name);
        $this->assertSame('Aritex SRL', $user->name);
        $this->assertSame('Bikinis Bros S.A.', $contact->company_name);
        $this->assertSame('VAT-KEEP-ME', $contact->company_id);
    }

    public function test_dry_run_and_idempotent_second_pass(): void
    {
        $collection = Collection::factory()->create();
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_name' => 'STARFISH',
            'color_code' => '104',
        ]);

        $dry = UppercaseNameFixer::fixColors(collect([$color]), dryRun: true);
        $this->assertSame(1, $dry['updated']);
        $this->assertSame('STARFISH', $color->fresh()->color_name);

        UppercaseNameFixer::fixColors(collect([$color]), dryRun: false);
        $this->assertSame('Starfish', $color->fresh()->color_name);

        $again = UppercaseNameFixer::fixColors(collect([$color->fresh()]), dryRun: false);
        $this->assertSame(0, $again['updated']);
        $this->assertSame([], $again['changes']);
    }

    public function test_artisan_command_runs(): void
    {
        $this->artisan('app:fix-uppercase-names')
            ->assertSuccessful();
    }
}

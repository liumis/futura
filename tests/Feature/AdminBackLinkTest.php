<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Resources\Employees\EmployeeResource;
use App\Models\Employee;
use App\Models\User;
use App\Support\AdminBackLink;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminBackLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_parent_breadcrumb_is_the_closest_page_above(): void
    {
        $index = url('/employees');
        $edit = url('/employees/1/edit');
        $current = url('/employees/1/payslips');

        $parent = AdminBackLink::fromBreadcrumbs([
            $index => 'Employees',
            $edit => 'Deividas Arman',
            'Payslips',
        ], $current);

        $this->assertSame($edit, $parent['url'] ?? null);
        $this->assertSame('Deividas Arman', $parent['label'] ?? null);
    }

    public function test_list_page_has_no_parent_to_go_back_to(): void
    {
        $index = url('/employees');

        $this->assertNull(AdminBackLink::fromBreadcrumbs([
            $index => 'Employees',
            'Employees',
        ], $index));
    }

    public function test_back_link_shows_on_list_pages_and_inner_pages(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-back@example.com']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $employee = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
        ]);
        $dashboard = Dashboard::getUrl();
        $index = EmployeeResource::getUrl('index');

        $this->from($dashboard)->get($index)
            ->assertOk()
            ->tap(fn ($response) => $this->assertBackHref($response->getContent(), $dashboard));

        $this->get($index)
            ->assertOk()
            ->tap(fn ($response) => $this->assertBackHref($response->getContent(), $dashboard));

        $this->from($index)->get($dashboard)
            ->assertOk()
            ->tap(fn ($response) => $this->assertBackHref($response->getContent(), $index));

        $this->from('https://evil.example/phish')->get($dashboard)
            ->assertOk()
            ->assertDontSee('fi-topbar-back', false);

        $editUrl = EmployeeResource::getUrl('edit', ['record' => $employee]);
        $payslips = $this->from($editUrl)->get(EmployeeResource::getUrl('payslips', ['record' => $employee]));
        $payslips->assertOk();
        $this->assertBackHref($payslips->getContent(), $editUrl);

        $direct = $this->from('https://evil.example/phish')->get(EmployeeResource::getUrl('payslips', ['record' => $employee]));
        $direct->assertOk();
        $this->assertBackHref($direct->getContent(), $editUrl);
        $this->assertDoesNotMatchRegularExpression('/class="fi-topbar-back"[^>]*evil\.example|href="https:\/\/evil\.example/s', $direct->getContent());
    }

    private function assertBackHref(string $html, string $url): void
    {
        $quoted = preg_quote($url, '/');
        $this->assertMatchesRegularExpression(
            '/<a\s[^>]*href="'.$quoted.'"[^>]*class="fi-topbar-back"|<a\s[^>]*class="fi-topbar-back"[^>]*href="'.$quoted.'"/s',
            $html,
        );
    }
}

<?php

namespace Tests\Unit;

use App\Services\AdminNavigation;
use Filament\Navigation\NavigationItem;
use Tests\TestCase;

class AdminNavigationNestingTest extends TestCase
{
    public function test_nests_report_pages_under_reports_parent(): void
    {
        $reports = NavigationItem::make('Reports')
            ->label('Reports')
            ->url('/admin/employee-reports')
            ->sort(90);

        $du = NavigationItem::make('DU report')
            ->label('DU report')
            ->parentItem('Reports')
            ->url('/admin/du-report')
            ->sort(1);

        $gpm = NavigationItem::make('GPM 313')
            ->label('GPM 313')
            ->parentItem('Reports')
            ->url('/admin/gpm313-report')
            ->sort(2);

        $employees = NavigationItem::make('Employees')
            ->label('Employees')
            ->url('/admin/employees')
            ->sort(1);

        $nested = AdminNavigation::nestItemsByParent([$gpm, $employees, $du, $reports]);

        $this->assertCount(2, $nested);
        $this->assertSame('Employees', $nested[0]->getLabel());
        $this->assertSame('Reports', $nested[1]->getLabel());

        $children = collect($nested[1]->getChildItems())->map->getLabel()->all();
        $this->assertSame(['DU report', 'GPM 313'], $children);
    }

    public function test_keeps_orphans_when_parent_is_missing(): void
    {
        $orphan = NavigationItem::make('GPM 313')
            ->label('GPM 313')
            ->parentItem('Reports')
            ->url('/admin/gpm313-report')
            ->sort(2);

        $nested = AdminNavigation::nestItemsByParent([$orphan]);

        $this->assertCount(1, $nested);
        $this->assertSame('GPM 313', $nested[0]->getLabel());
        $this->assertSame([], $nested[0]->getChildItems());
    }
}

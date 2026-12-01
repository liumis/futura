<?php

namespace App\Console\Commands;

use App\Services\ColorReorderPolicy;
use Illuminate\Console\Command;

class RefreshColorRecommendedStock extends Command
{
    protected $signature = 'colors:refresh-recommended {--dry-run : Count changes without writing}';

    protected $description = 'Recompute color recommended_stock / default_order from trailing sales (ORDER_POLICY)';

    public function handle(): int
    {
        ColorReorderPolicy::clearCache();

        $dryRun = (bool) $this->option('dry-run');
        $stats = ColorReorderPolicy::refreshAll($dryRun);

        $this->info(($dryRun ? '[dry-run] ' : '').'Recommended stock refreshed from trailing '.ColorReorderPolicy::TRAILING_MONTHS.' months of sales');
        $this->table(
            ['Metric', 'Count'],
            [
                ['Colors scanned', $stats['colors']],
                ['Updated', $stats['updated']],
            ],
        );

        return self::SUCCESS;
    }
}

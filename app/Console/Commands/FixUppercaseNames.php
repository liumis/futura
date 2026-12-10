<?php

namespace App\Console\Commands;

use App\Services\UppercaseNameFixer;
use Illuminate\Console\Command;

class FixUppercaseNames extends Command
{
    protected $signature = 'app:fix-uppercase-names
        {--dry-run : Show renames without saving}';

    protected $description = 'Title-case ALL-CAPS product/color/customer names (codes untouched); safe on every deploy';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = UppercaseNameFixer::run($dryRun);

        if ($result['changes'] === []) {
            $this->info('No ALL-CAPS display names needed changes.');

            return self::SUCCESS;
        }

        foreach ($result['changes'] as $change) {
            $this->line(sprintf(
                '%s #%d.%s: %s → %s',
                $change['model'],
                $change['id'],
                $change['field'],
                $change['from'],
                $change['to'],
            ));
        }

        $this->info(($dryRun ? 'Would update' : 'Updated').' '
            .$result['updated'].' record(s), '
            .count($result['changes']).' field(s).');

        return self::SUCCESS;
    }
}

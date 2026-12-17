<?php

namespace App\Console\Commands;

use App\Services\HistoricalCompanyOrderImporter;
use Illuminate\Console\Command;
use Throwable;

class ImportIsakymaiFolder extends Command
{
    protected $signature = 'app:import-isakymai-folder
                            {--dir= : Folder with įsakymai files (default: Downloads/isakymai)}
                            {--dry-run : List files that would be imported}
                            {--skip-documents : Create DB rows without SharePoint upload}';

    protected $description = 'Import all files from a local įsakymai folder into Documents / SharePoint (documents/Įsakymai)';

    public function handle(): int
    {
        $directory = $this->option('dir')
            ?: rtrim((string) getenv('USERPROFILE'), '\\/').DIRECTORY_SEPARATOR.'Downloads'.DIRECTORY_SEPARATOR.'isakymai';

        if ($this->option('dry-run')) {
            if (! is_dir($directory)) {
                $this->error('Directory not found: '.$directory);

                return self::FAILURE;
            }

            $files = array_values(array_filter(
                scandir($directory) ?: [],
                fn (string $file): bool => $file !== '.' && $file !== '..' && is_file($directory.DIRECTORY_SEPARATOR.$file),
            ));
            natcasesort($files);

            foreach ($files as $file) {
                $meta = HistoricalCompanyOrderImporter::parseFolderFileMeta($file);
                $this->info(sprintf('%s → %s (%s)', $file, $meta['name'], $meta['date']));
            }

            $this->line(count($files).' file(s) in '.$directory);

            return self::SUCCESS;
        }

        try {
            $results = HistoricalCompanyOrderImporter::importFolder(
                $directory,
                ! (bool) $this->option('skip-documents'),
            );
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        foreach ($results as $result) {
            $this->info(sprintf(
                '#%d %s ← %s',
                $result['document_id'],
                $result['name'],
                $result['file'],
            ));
            if (filled($result['path'])) {
                $this->line('  SP: '.$result['path']);
            }
            if (filled($result['web_url'])) {
                $this->line('  URL: '.$result['web_url']);
            }
        }

        $this->line(count($results).' document(s) imported.');

        return self::SUCCESS;
    }
}

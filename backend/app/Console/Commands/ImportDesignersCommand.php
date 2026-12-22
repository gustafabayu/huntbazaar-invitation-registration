<?php

namespace App\Console\Commands;

use App\Services\DesignerCatalogImporter;
use Illuminate\Console\Command;
use RuntimeException;

class ImportDesignersCommand extends Command
{
    protected $signature = 'designers:import
                            {--file= : Path to a designer snapshot JSON file (defaults to the bundled HuntStreet snapshot)}';

    protected $description = 'Import the HuntStreet designer snapshot idempotently';

    public function handle(): int
    {
        $path = $this->option('file') ?: database_path('data/huntstreet-designers.json');

        try {
            $report = app(DesignerCatalogImporter::class)->importFromFile((string) $path);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Designer catalog import complete.');
        $this->line("Source: {$report['source_url']}");
        $this->line("Synced at: {$report['source_synced_at']}");
        $this->line("Total rows: {$report['total']}");
        $this->line("Imported: {$report['created']}");
        $this->line("Updated: {$report['updated']}");
        $this->line("Unchanged: {$report['unchanged']}");
        $this->line("Deactivated: {$report['deactivated']}");
        $this->line('Duplicate name groups: '.count($report['duplicates']));

        foreach ($report['duplicates'] as $group) {
            $items = array_map(
                static fn (array $item): string => "{$item['code']}={$item['name']}",
                $group['designers'],
            );
            $this->line("  - {$group['normalized_name']}: ".implode(' | ', $items));
        }

        $this->line('Failed rows: '.count($report['failed']));

        foreach ($report['failed'] as $failure) {
            $this->warn("  - {$failure}");
        }

        return $report['failed'] === [] ? self::SUCCESS : self::FAILURE;
    }
}

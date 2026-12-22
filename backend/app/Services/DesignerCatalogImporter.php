<?php

namespace App\Services;

use App\Models\Designer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Imports a HuntStreet designer snapshot into the local catalogue.
 *
 * TECH-DEC-005 (approved 2026-12-20): the HuntStreet designer code, stored
 * lowercased in designers.slug, is the stable identity key. Display names are
 * preserved, same-name entries with different codes stay separate, and codes
 * missing from a newer snapshot are deactivated rather than deleted.
 */
class DesignerCatalogImporter
{
    public function importFromFile(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("Designer snapshot file is not readable: {$path}");
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Designer snapshot file could not be read: {$path}");
        }

        try {
            $snapshot = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Designer snapshot is not valid JSON.', 0, $exception);
        }

        if (! is_array($snapshot)) {
            throw new RuntimeException('Designer snapshot must be a JSON object.');
        }

        return $this->import($snapshot);
    }

    public function import(array $snapshot): array
    {
        $sourceName = $snapshot['source_name'] ?? 'HuntStreet';
        if (! is_string($sourceName) || trim($sourceName) === '') {
            throw new RuntimeException('Designer snapshot source_name must be a non-empty string.');
        }
        $sourceName = trim($sourceName);

        $sourceUrl = $snapshot['source_url'] ?? null;
        if (! is_string($sourceUrl) || trim($sourceUrl) === '' || filter_var($sourceUrl, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('Designer snapshot source_url must be a valid URL.');
        }
        $sourceUrl = trim($sourceUrl);

        $syncedAtValue = $snapshot['source_synced_at'] ?? null;
        if (! is_string($syncedAtValue) || trim($syncedAtValue) === '') {
            throw new RuntimeException('Designer snapshot source_synced_at is required.');
        }

        try {
            $syncedAt = CarbonImmutable::parse($syncedAtValue);
        } catch (Throwable) {
            throw new RuntimeException('Designer snapshot source_synced_at is not a valid timestamp.');
        }

        $entries = $snapshot['designers'] ?? null;
        if (! is_array($entries) || array_is_list($entries) === false) {
            throw new RuntimeException('Designer snapshot designers must be a list.');
        }

        if ($entries === []) {
            throw new RuntimeException('Designer snapshot contains no designers.');
        }

        $failures = [];
        $seenSlugs = [];
        $validRows = [];

        foreach ($entries as $index => $entry) {
            $rowNumber = $index + 1;

            if (! is_array($entry)) {
                $failures[] = "Row {$rowNumber}: entry must be an object.";

                continue;
            }

            $code = $entry['code'] ?? null;
            $name = $entry['name'] ?? null;

            if (! is_string($code) || trim($code) === '') {
                $failures[] = "Row {$rowNumber}: missing designer code.";

                continue;
            }

            $code = trim($code);
            $slug = mb_strtolower($code, 'UTF-8');

            if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) !== 1) {
                $failures[] = "Row {$rowNumber}: invalid designer code \"{$code}\".";

                continue;
            }

            if (isset($seenSlugs[$slug])) {
                $failures[] = "Row {$rowNumber}: duplicate designer code \"{$code}\".";

                continue;
            }

            $seenSlugs[$slug] = true;

            if (! is_string($name) || trim($name) === '') {
                $failures[] = "Row {$rowNumber}: missing designer name for code \"{$code}\".";

                continue;
            }

            $name = trim($name);

            $validRows[] = [
                'slug' => $slug,
                'code' => $code,
                'name' => $name,
                'normalized_name' => $this->normalizeName($name),
            ];
        }

        if ($validRows === []) {
            throw new RuntimeException('Designer snapshot contains no valid designer rows.');
        }

        $duplicates = [];
        $groupedByNormalized = [];
        foreach ($validRows as $row) {
            $groupedByNormalized[$row['normalized_name']][] = [
                'code' => $row['code'],
                'name' => $row['name'],
            ];
        }
        foreach ($groupedByNormalized as $normalizedName => $group) {
            if (count($group) > 1) {
                $duplicates[] = [
                    'normalized_name' => $normalizedName,
                    'designers' => $group,
                ];
            }
        }

        $created = 0;
        $updated = 0;
        $unchanged = 0;
        $deactivated = 0;

        DB::transaction(function () use (
            $validRows,
            $seenSlugs,
            $sourceName,
            $sourceUrl,
            $syncedAt,
            &$created,
            &$updated,
            &$unchanged,
            &$deactivated,
        ): void {
            foreach ($validRows as $row) {
                $designer = Designer::query()->where('slug', $row['slug'])->first();

                if ($designer === null) {
                    Designer::create([
                        'name' => $row['name'],
                        'normalized_name' => $row['normalized_name'],
                        'slug' => $row['slug'],
                        'source_name' => $sourceName,
                        'source_url' => $sourceUrl,
                        'source_synced_at' => $syncedAt,
                        'is_active' => true,
                    ]);
                    $created++;

                    continue;
                }

                $designer->fill([
                    'name' => $row['name'],
                    'normalized_name' => $row['normalized_name'],
                    'source_name' => $sourceName,
                    'source_url' => $sourceUrl,
                    'source_synced_at' => $syncedAt,
                    'is_active' => true,
                ]);

                if ($designer->isDirty()) {
                    $designer->save();
                    $updated++;
                } else {
                    $unchanged++;
                }
            }

            $missing = Designer::query()
                ->where('source_name', $sourceName)
                ->whereNotNull('slug')
                ->where('is_active', true)
                ->whereNotIn('slug', array_keys($seenSlugs))
                ->get();

            foreach ($missing as $designer) {
                $designer->is_active = false;
                $designer->save();
                $deactivated++;
            }
        });

        return [
            'total' => count($entries),
            'created' => $created,
            'updated' => $updated,
            'unchanged' => $unchanged,
            'deactivated' => $deactivated,
            'duplicates' => $duplicates,
            'failed' => $failures,
            'source_name' => $sourceName,
            'source_url' => $sourceUrl,
            'source_synced_at' => $syncedAt->toIso8601String(),
        ];
    }

    public function normalizeName(string $name): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($name));

        return mb_strtolower($collapsed ?? trim($name), 'UTF-8');
    }
}

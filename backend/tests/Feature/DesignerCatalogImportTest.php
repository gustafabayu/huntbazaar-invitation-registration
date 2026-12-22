<?php

namespace Tests\Feature;

use App\Models\Designer;
use App\Services\DesignerCatalogImporter;
use Carbon\CarbonImmutable;
use Database\Seeders\DesignerCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class DesignerCatalogImportTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_bundled_snapshot_imports_idempotently_with_source_metadata(): void
    {
        $fixturePath = database_path('data/huntstreet-designers.json');
        $fixture = json_decode((string) file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);
        $expectedTotal = count($fixture['designers']);

        $report = app(DesignerCatalogImporter::class)->importFromFile($fixturePath);

        $this->assertSame($expectedTotal, $report['total']);
        $this->assertSame($expectedTotal, $report['created']);
        $this->assertSame(0, $report['updated']);
        $this->assertSame(0, $report['unchanged']);
        $this->assertSame(0, $report['deactivated']);
        $this->assertSame(11, count($report['duplicates']));
        $this->assertSame([], $report['failed']);
        $this->assertSame($expectedTotal, Designer::count());
        $this->assertSame($expectedTotal, Designer::where('is_active', true)->count());

        $hermes = Designer::where('slug', 'her')->sole();
        $this->assertSame('Hermès', $hermes->name);
        $this->assertSame('HuntStreet', $hermes->source_name);
        $this->assertSame('https://www.huntstreet.com/designer', $hermes->source_url);
        $this->assertSame('hermès', $hermes->normalized_name);
        $this->assertTrue($hermes->source_synced_at->equalTo(
            CarbonImmutable::parse('2026-12-20T22:36:15+07:00'),
        ));

        $this->assertSame('& Other Stories', Designer::where('slug', 'aos')->value('name'));
        $this->assertSame('Études Studio', Designer::where('slug', 'ets')->value('name'));

        $amouageVariants = Designer::whereIn('slug', ['amg', 'aou'])->orderBy('slug')->get();
        $this->assertSame(['amg', 'aou'], $amouageVariants->pluck('slug')->all());
        $this->assertSame(['Amouage', 'AMOUAGE'], $amouageVariants->pluck('name')->all());

        $secondReport = app(DesignerCatalogImporter::class)->importFromFile($fixturePath);

        $this->assertSame(0, $secondReport['created']);
        $this->assertSame(0, $secondReport['updated']);
        $this->assertSame($expectedTotal, $secondReport['unchanged']);
        $this->assertSame(0, $secondReport['deactivated']);
        $this->assertSame($expectedTotal, Designer::count());
    }

    public function test_designer_catalog_seeder_is_idempotent(): void
    {
        $fixture = json_decode(
            (string) file_get_contents(database_path('data/huntstreet-designers.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->seed(DesignerCatalogSeeder::class);
        $this->seed(DesignerCatalogSeeder::class);

        $this->assertSame(count($fixture['designers']), Designer::count());
        $this->assertSame(0, Designer::where('is_active', false)->count());
    }

    public function test_refresh_updates_renames_and_deactivates_missing_without_deleting(): void
    {
        $importer = app(DesignerCatalogImporter::class);
        $v1 = $this->writeSnapshot([
            'source_url' => 'https://example.com/designers-v1',
            'source_synced_at' => '2026-12-19T10:00:00+07:00',
            'designers' => [
                ['code' => 'AAA', 'name' => 'Alpha'],
                ['code' => 'BBB', 'name' => 'Alpha'],
                ['code' => 'CCC', 'name' => 'Gamma'],
            ],
        ]);

        $first = $importer->importFromFile($v1);

        $this->assertSame(3, $first['created']);
        $this->assertSame([], $first['failed']);
        $this->assertSame(1, count($first['duplicates']));
        $this->assertSame(['aaa', 'bbb'], Designer::where('normalized_name', 'alpha')->orderBy('slug')->pluck('slug')->all());

        $v2 = $this->writeSnapshot([
            'source_url' => 'https://example.com/designers-v2',
            'source_synced_at' => '2026-12-20T10:00:00+07:00',
            'designers' => [
                ['code' => 'AAA', 'name' => 'Alpha Renamed'],
                ['code' => 'CCC', 'name' => 'Gamma'],
                ['code' => 'DDD', 'name' => 'Delta'],
            ],
        ]);

        $second = $importer->importFromFile($v2);

        $this->assertSame(1, $second['created']);
        $this->assertSame(2, $second['updated']);
        $this->assertSame(0, $second['unchanged']);
        $this->assertSame(1, $second['deactivated']);
        $this->assertSame(4, Designer::count());
        $this->assertSame(3, Designer::where('is_active', true)->count());

        $aaa = Designer::where('slug', 'aaa')->sole();
        $this->assertSame('Alpha Renamed', $aaa->name);
        $this->assertSame('alpha renamed', $aaa->normalized_name);
        $this->assertSame('https://example.com/designers-v2', $aaa->source_url);
        $this->assertTrue($aaa->source_synced_at->equalTo(
            CarbonImmutable::parse('2026-12-20T10:00:00+07:00'),
        ));

        $bbb = Designer::where('slug', 'bbb')->sole();
        $this->assertFalse($bbb->is_active);
        $this->assertSame('Alpha', $bbb->name);

        $this->assertTrue(Designer::where('slug', 'ccc')->sole()->is_active);
        $this->assertTrue(Designer::where('slug', 'ddd')->sole()->is_active);

        $repeat = $importer->importFromFile($v2);

        $this->assertSame(0, $repeat['created']);
        $this->assertSame(0, $repeat['updated']);
        $this->assertSame(3, $repeat['unchanged']);
        $this->assertSame(0, $repeat['deactivated']);
    }

    public function test_returning_code_is_reactivated(): void
    {
        $importer = app(DesignerCatalogImporter::class);
        $onlyB = $this->writeSnapshot([
            'designers' => [
                ['code' => 'BBB', 'name' => 'Beta'],
            ],
        ]);
        $withA = $this->writeSnapshot([
            'designers' => [
                ['code' => 'AAA', 'name' => 'Alpha'],
                ['code' => 'BBB', 'name' => 'Beta'],
            ],
        ]);

        $importer->importFromFile($withA);
        $deactivateA = $importer->importFromFile($onlyB);
        $this->assertSame(1, $deactivateA['deactivated']);
        $this->assertFalse(Designer::where('slug', 'aaa')->sole()->is_active);

        $reactivateA = $importer->importFromFile($withA);
        $this->assertSame(1, $reactivateA['updated']);
        $this->assertSame(0, $reactivateA['deactivated']);
        $this->assertTrue(Designer::where('slug', 'aaa')->sole()->is_active);
        $this->assertSame(2, Designer::count());
    }

    public function test_invalid_rows_are_reported_and_command_fails_when_rows_fail(): void
    {
        $path = $this->writeSnapshot([
            'designers' => [
                ['code' => 'OK1', 'name' => 'Okay'],
                ['name' => 'Missing Code'],
                ['code' => 'NONAME', 'name' => '   '],
                ['code' => 'OK1', 'name' => 'Duplicate Row'],
                ['code' => 'bad code', 'name' => 'Invalid Code'],
            ],
        ]);

        $report = app(DesignerCatalogImporter::class)->importFromFile($path);

        $this->assertSame(1, $report['created']);
        $this->assertSame(4, count($report['failed']));
        $this->assertStringContainsString('Row 2: missing designer code.', $report['failed'][0]);
        $this->assertStringContainsString('Row 3: missing designer name for code "NONAME".', $report['failed'][1]);
        $this->assertStringContainsString('Row 4: duplicate designer code "OK1".', $report['failed'][2]);
        $this->assertStringContainsString('Row 5: invalid designer code "bad code".', $report['failed'][3]);
        $this->assertSame('Okay', Designer::where('slug', 'ok1')->sole()->name);

        $this->artisan('designers:import', ['--file' => $path])
            ->expectsOutput('Designer catalog import complete.')
            ->expectsOutput('Failed rows: 4')
            ->assertFailed();
    }

    public function test_import_command_reports_snapshot_counts_and_succeeds(): void
    {
        $path = $this->writeSnapshot([
            'source_url' => 'https://example.com/designers',
            'source_synced_at' => '2026-12-20T12:00:00+07:00',
            'designers' => [
                ['code' => 'AAA', 'name' => 'Alpha'],
                ['code' => 'BBB', 'name' => 'Beta'],
            ],
        ]);

        $this->artisan('designers:import', ['--file' => $path])
            ->expectsOutput('Designer catalog import complete.')
            ->expectsOutput('Imported: 2')
            ->expectsOutput('Updated: 0')
            ->expectsOutput('Unchanged: 0')
            ->expectsOutput('Deactivated: 0')
            ->expectsOutput('Duplicate name groups: 0')
            ->expectsOutput('Failed rows: 0')
            ->assertSuccessful();

        $this->artisan('designers:import', ['--file' => $path])
            ->expectsOutput('Imported: 0')
            ->expectsOutput('Updated: 0')
            ->expectsOutput('Unchanged: 2')
            ->assertSuccessful();

        $this->assertSame(2, Designer::count());
    }

    public function test_missing_or_invalid_snapshot_file_fails_safely(): void
    {
        $this->artisan('designers:import', ['--file' => 'C:/definitely-missing/designers.json'])
            ->expectsOutputToContain('Designer snapshot file is not readable')
            ->assertFailed();

        $invalidJson = $this->writeRawFile('{not json');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Designer snapshot is not valid JSON.');

        app(DesignerCatalogImporter::class)->importFromFile($invalidJson);
    }

    public function test_snapshot_requires_metadata_and_non_empty_designers(): void
    {
        $importer = app(DesignerCatalogImporter::class);

        foreach ([
            ['source_synced_at' => '2026-12-20T12:00:00+07:00', 'designers' => [['code' => 'A', 'name' => 'A']]],
            ['source_url' => 'not-a-url', 'source_synced_at' => '2026-12-20T12:00:00+07:00', 'designers' => [['code' => 'A', 'name' => 'A']]],
            ['source_url' => 'https://example.com/designers', 'source_synced_at' => 'not-a-date', 'designers' => [['code' => 'A', 'name' => 'A']]],
            ['source_url' => 'https://example.com/designers', 'source_synced_at' => '2026-12-20T12:00:00+07:00', 'designers' => []],
        ] as $snapshot) {
            try {
                $importer->import($snapshot);
                $this->fail('Expected invalid snapshot metadata to throw.');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, Designer::count());
    }

    private function writeSnapshot(array $overrides): string
    {
        $snapshot = array_merge([
            'source_name' => 'HuntStreet',
            'source_url' => 'https://example.com/designers',
            'source_synced_at' => '2026-12-20T10:00:00+07:00',
        ], $overrides);

        return $this->writeRawFile(json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function writeRawFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'huntbazaar-designers-');
        $this->assertNotFalse($path);
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }
}

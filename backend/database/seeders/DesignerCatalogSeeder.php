<?php

namespace Database\Seeders;

use App\Services\DesignerCatalogImporter;
use Illuminate\Database\Seeder;

class DesignerCatalogSeeder extends Seeder
{
    public function run(): void
    {
        app(DesignerCatalogImporter::class)->importFromFile(
            database_path('data/huntstreet-designers.json'),
        );
    }
}

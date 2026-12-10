<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function shouldRun(): bool
    {
        return config('addressing.features.spatial.postgis') === true;
    }

    public function up(): void
    {
        if (! $this->shouldRun()) {
            return;
        }

        $this->requireExtension('postgis');
        $connection = DB::connection();
        $grammar = $connection->getQueryGrammar();
        $addresses = $grammar->wrapTable('addresses');
        $addressAreas = $grammar->wrapTable('address_areas');

        DB::statement("ALTER TABLE {$addresses} ADD COLUMN IF NOT EXISTS \"location\" geography(Point, 4326) GENERATED ALWAYS AS (CASE WHEN latitude BETWEEN -90 AND 90 AND longitude BETWEEN -180 AND 180 THEN ST_SetSRID(ST_MakePoint(longitude, latitude), 4326)::geography END) STORED");
        $index = $grammar->wrap($connection->getTablePrefix() . 'addr_location_fe79d7d4f725');
        DB::statement("CREATE INDEX IF NOT EXISTS {$index} ON {$addresses} USING GIST (\"location\")");
        DB::statement("ALTER TABLE {$addressAreas} ADD COLUMN IF NOT EXISTS \"location\" geography(Point, 4326) GENERATED ALWAYS AS (CASE WHEN latitude BETWEEN -90 AND 90 AND longitude BETWEEN -180 AND 180 THEN ST_SetSRID(ST_MakePoint(longitude, latitude), 4326)::geography END) STORED");
        $index2 = $grammar->wrap($connection->getTablePrefix() . 'addr_location_0b41bda5cc6b');
        DB::statement("CREATE INDEX IF NOT EXISTS {$index2} ON {$addressAreas} USING GIST (\"location\")");
        DB::statement("ALTER TABLE {$addressAreas} ADD COLUMN IF NOT EXISTS \"boundary\" geometry(MultiPolygon, 4326)");
        $index3 = $grammar->wrap($connection->getTablePrefix() . 'addr_boundary_0b41bda5cc6b');
        DB::statement("CREATE INDEX IF NOT EXISTS {$index3} ON {$addressAreas} USING GIST (\"boundary\")");
    }

    private function requireExtension(string $extension): void
    {
        $connection = Schema::getConnection();

        if ($connection->pretending()) {
            return;
        }

        if (! $connection->scalar('SELECT EXISTS (SELECT 1 FROM pg_extension WHERE extname = ?)', [$extension], false)) {
            throw new LogicException("Install the PostgreSQL [{$extension}] extension before running the addressing spatial migration.");
        }
    }
};

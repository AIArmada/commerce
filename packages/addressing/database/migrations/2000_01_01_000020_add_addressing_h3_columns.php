<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function shouldRun(): bool
    {
        return config('addressing.features.spatial.h3') === true;
    }

    public function up(): void
    {
        if (! $this->shouldRun()) {
            return;
        }

        $this->requireExtension('h3');
        DB::statement('ALTER TABLE "addresses" ADD COLUMN IF NOT EXISTS "h3_cell" h3index GENERATED ALWAYS AS (CASE WHEN latitude BETWEEN -90 AND 90 AND longitude BETWEEN -180 AND 180 THEN h3_latlng_to_cell(point(longitude, latitude), 9) END) STORED');
        DB::statement('CREATE INDEX IF NOT EXISTS "addr_h3_cell_fe79d7d4f725" ON "addresses" USING BTREE ("h3_cell")');
        DB::statement('ALTER TABLE "address_areas" ADD COLUMN IF NOT EXISTS "h3_cell" h3index GENERATED ALWAYS AS (CASE WHEN latitude BETWEEN -90 AND 90 AND longitude BETWEEN -180 AND 180 THEN h3_latlng_to_cell(point(longitude, latitude), 9) END) STORED');
        DB::statement('CREATE INDEX IF NOT EXISTS "addr_h3_cell_0b41bda5cc6b" ON "address_areas" USING BTREE ("h3_cell")');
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

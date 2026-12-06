<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $zones = (string) config('tax.database.tables.tax_zones', 'tax_zones');
        $areas = (string) config('tax.database.tables.tax_zone_areas', 'tax_zone_areas');

        Schema::create($zones, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('name');
            $table->string('code');
            $table->text('description')->nullable();
            $table->uuid('country_id')->nullable();
            $table->uuid('state_id')->nullable();
            $table->boolean('is_additive')->default(false);
            $table->string('jurisdiction_level')->default('national');
            $table->boolean('requires_jurisdiction_confirmation')->default(false);
            $table->integer('priority')->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('prices_include_tax')->nullable();
            $table->boolean('shipping_taxable')->nullable();
            $table->timestampsTz();
            $table->index(['owner_type', 'owner_id', 'code']);
            $table->index(['country_id', 'state_id', 'is_active', 'is_additive', 'priority'], 'tax_zones_geography_resolution_index');
            $table->index('state_id');
            $table->index('is_default');
        });

        Schema::create($areas, function (Blueprint $table): void {
            $table->uuid('tax_zone_id');
            $table->uuid('address_area_id');
            $table->primary(['tax_zone_id', 'address_area_id']);
            $table->index('address_area_id');
        });
    }
};

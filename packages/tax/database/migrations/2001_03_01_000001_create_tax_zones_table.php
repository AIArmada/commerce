<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $jsonColumnType = commerce_json_column_type('tax', 'jsonb');

        $useGin = Schema::getConnection()->getDriverName() === 'pgsql' && $jsonColumnType === 'jsonb';

        Schema::create((string) config('tax.database.tables.tax_zones', 'tax_zones'), function (Blueprint $table) use ($jsonColumnType, $useGin): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('name');
            $table->string('code');
            $table->text('description')->nullable();

            // Zone type: country, state, postcode
            $table->string('type')->default('country');

            // Exclusive zones establish a base; additive zones contribute independent jurisdictions.
            $table->boolean('is_additive')->default(false);
            $table->string('jurisdiction_level')->default('national');
            $table->boolean('requires_jurisdiction_confirmation')->default(false);

            // Geographic matching
            $table->{$jsonColumnType}('countries')->nullable(); // ['MY', 'SG']
            $table->{$jsonColumnType}('states')->nullable();    // ['Selangor', 'Perak']
            $table->{$jsonColumnType}('postcodes')->nullable(); // ['10000-19999', '50*']

            // Priority for zone matching (higher = checked first)
            $table->integer('priority')->default(0);

            // Flags
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);

            $table->boolean('prices_include_tax')->nullable();
            $table->boolean('shipping_taxable')->nullable();

            $table->timestampsTz();

            // Indexes
            $table->index('code');
            $table->index(['owner_type', 'owner_id', 'code']);
            $table->index(['is_active', 'priority']);
            $table->index(['is_additive', 'is_active', 'priority'], 'tax_zones_layer_resolution_index');
            $table->index('is_default');

            if ($useGin) {
                $table->index('countries', algorithm: 'gin');
                $table->index('states', algorithm: 'gin');
            }
        });
    }
};

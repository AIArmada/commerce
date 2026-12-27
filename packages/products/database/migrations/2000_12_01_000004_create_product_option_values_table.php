<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('products.database.tables.option_values', 'product_option_values'), function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->nullableUuidMorphs('owner');

            $table->foreignUuid('option_id');

            $table->string('name');
            $table->unsignedInteger('position')->default(0);

            $table->string('swatch_color', 9)->nullable();
            $table->string('swatch_image', 2048)->nullable();

            $table->jsonb('metadata')->nullable();

            $table->timestampsTz();

            $table->index(['option_id', 'position']);
        });
    }
};

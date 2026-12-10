<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_attribute_values', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->nullableUuidMorphs('owner');

            $table->foreignUuid('attribute_id');

            $table->uuidMorphs('attributable');

            $table->text('value')->nullable();

            $table->string('locale', 10)->nullable();

            $table->timestampsTz();

            $table->index('attribute_id');
        });

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_attribute_values_identity_locale_unique" ON "product_attribute_values" ("attribute_id", "attributable_type", "attributable_id", "locale") WHERE "locale" IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_attribute_values_identity_default_locale_unique" ON "product_attribute_values" ("attribute_id", "attributable_type", "attributable_id", "locale") WHERE "locale" IS NULL');
    }
};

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
        Schema::create('product_variants', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->nullableUuidMorphs('owner');

            $table->foreignUuid('product_id');

            $table->string('name')->nullable();

            $table->string('sku');
            $table->string('combination_key')->nullable();
            $table->string('barcode')->nullable();

            $table->unsignedBigInteger('price')->nullable();
            $table->string('price_mode')->nullable();
            $table->unsignedInteger('discount_basis_points')->nullable();
            $table->unsignedBigInteger('compare_price')->nullable();
            $table->unsignedBigInteger('cost')->nullable();

            $table->decimal('weight', 10, 2)->nullable();
            $table->decimal('length', 10, 2)->nullable();
            $table->decimal('width', 10, 2)->nullable();
            $table->decimal('height', 10, 2)->nullable();

            $table->boolean('is_default')->default(false);
            $table->boolean('is_enabled')->default(true);
            $table->timestampTz('deactivated_at')->nullable();

            $table->jsonb('metadata')->nullable();

            $table->timestampsTz();

            $table->index('product_id');
            $table->index('is_enabled');
            $table->index('is_default');
            $table->index('deactivated_at');
        });

                DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_variants_sku_owner_unique" ON "product_variants" ("owner_type", "owner_id", "sku") WHERE "owner_type" IS NOT NULL AND "owner_id" IS NOT NULL AND "sku" IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_variants_sku_global_unique" ON "product_variants" ("sku") WHERE "owner_type" IS NULL AND "owner_id" IS NULL AND "sku" IS NOT NULL');
                DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_variants_combination_key_owner_unique" ON "product_variants" ("owner_type", "owner_id", "combination_key") WHERE "owner_type" IS NOT NULL AND "owner_id" IS NOT NULL AND "combination_key" IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_variants_combination_key_global_unique" ON "product_variants" ("combination_key") WHERE "owner_type" IS NULL AND "owner_id" IS NULL AND "combination_key" IS NOT NULL');
    }
};

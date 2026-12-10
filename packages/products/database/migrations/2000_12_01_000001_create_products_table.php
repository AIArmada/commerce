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
        Schema::create('products', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->nullableUuidMorphs('owner');

            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->text('short_description')->nullable();
            $table->string('sku')->nullable();
            $table->string('barcode')->nullable();

            $table->string('type')->default('simple');
            $table->string('status')->default('draft');
            $table->string('visibility')->default('catalog_search');

            $table->unsignedBigInteger('price')->default(0);
            $table->string('price_mode')->default('fixed');
            $table->unsignedInteger('discount_basis_points')->default(0);
            $table->unsignedBigInteger('compare_price')->nullable();
            $table->unsignedBigInteger('cost')->nullable();
            $table->string('currency', 3)->default('MYR');

            $table->decimal('weight', 10, 2)->nullable();
            $table->decimal('length', 10, 2)->nullable();
            $table->decimal('width', 10, 2)->nullable();
            $table->decimal('height', 10, 2)->nullable();
            $table->string('weight_unit', 10)->default('kg');
            $table->string('dimension_unit', 10)->default('cm');

            $table->boolean('is_featured')->default(false);
            $table->boolean('is_taxable')->default(true);
            $table->boolean('requires_shipping')->default(true);
            $table->boolean('supports_variants')->default(false);
            $table->boolean('tracks_inventory')->default(true);

            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();

            $table->string('tax_class')->nullable();

            $table->jsonb('metadata')->nullable();

            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('deactivated_at')->nullable();
            $table->timestampTz('archived_at')->nullable();

            $table->timestampsTz();

            $table->index(['status', 'visibility']);
            $table->index('type');
            $table->index('is_featured');
            $table->index('price');
            $table->index('published_at');
            $table->index('deactivated_at');
            $table->index('archived_at');
        });

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "products_slug_owner_unique" ON "products" ("owner_type", "owner_id", "slug") WHERE "owner_type" IS NOT NULL AND "owner_id" IS NOT NULL AND "slug" IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "products_slug_global_unique" ON "products" ("slug") WHERE "owner_type" IS NULL AND "owner_id" IS NULL AND "slug" IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "products_sku_owner_unique" ON "products" ("owner_type", "owner_id", "sku") WHERE "owner_type" IS NOT NULL AND "owner_id" IS NOT NULL AND "sku" IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "products_sku_global_unique" ON "products" ("sku") WHERE "owner_type" IS NULL AND "owner_id" IS NULL AND "sku" IS NOT NULL');

    }
};

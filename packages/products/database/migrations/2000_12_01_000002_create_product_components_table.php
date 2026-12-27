<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $componentTableName = (string) config('products.database.tables.product_components', 'product_components');

        Schema::create($componentTableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->nullableUuidMorphs('owner');

            $table->foreignUuid('product_id');
            $table->foreignUuid('parent_variant_id')->nullable();
            $table->foreignUuid('component_product_id')->nullable();
            $table->string('buyable_type')->nullable();
            $table->string('buyable_id')->nullable();
            $table->foreignUuid('variant_id')->nullable();

            $table->unsignedInteger('quantity');
            $table->unsignedInteger('position')->default(0);
            $table->unsignedBigInteger('unit_price')->nullable();
            $table->jsonb('metadata')->nullable();

            $table->timestampsTz();

            $table->index(['product_id', 'position']);
            $table->index('component_product_id');
            $table->index('variant_id');
            $table->index(['product_id', 'parent_variant_id']);
            $table->index(['buyable_type', 'buyable_id']);
        });

        $connection = Schema::getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($componentTableName);
        $connection->statement("CREATE UNIQUE INDEX product_components_parent_buyable_unique ON {$table} (product_id, parent_variant_id, buyable_type, buyable_id) NULLS NOT DISTINCT WHERE buyable_id IS NOT NULL");
        $connection->statement("CREATE UNIQUE INDEX product_components_parent_component_variant_unique ON {$table} (product_id, parent_variant_id, component_product_id, variant_id) NULLS NOT DISTINCT WHERE component_product_id IS NOT NULL");
    }
};

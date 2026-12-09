<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jnt_order_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->index();
            $table->string('name', 200);
            $table->string('english_name', 200)->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('weight_grams');
            $table->unsignedBigInteger('unit_price_minor');
            $table->string('currency', 3)->default('MYR')->index();
            $table->jsonb('metadata')->nullable();
            $table->nullableMorphs('owner');
            $table->timestampsTz();

            $table->index(['order_id', 'name']);

            $table->index('metadata', 'jnt_order_items_metadata_gin_index', 'gin');
        });
    }
};

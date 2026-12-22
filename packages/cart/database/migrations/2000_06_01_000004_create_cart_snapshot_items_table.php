<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = (string) config('cart.database.tables.snapshot_items', 'cart_snapshot_items');
        Schema::create($tableName, function (Blueprint $table) use ($tableName): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('cart_id');
            $table->string('item_id')->index();
            $table->string('name');
            $table->unsignedInteger('price');
            $table->unsignedInteger('quantity');
            $table->jsonb('attributes')->nullable();
            $table->jsonb('conditions')->nullable();
            $table->string('associated_model')->nullable();
            $table->timestampsTz();

            $table->index(['cart_id', 'item_id']);
            $table->index('cart_id');
            $table->index('name');
            $table->index('price');
            $table->index('quantity');
            $table->index('associated_model');
            $table->index('created_at');
            $table->index('updated_at');

            $table->index('attributes', $tableName . '_attributes_gin_index', 'gin');
            $table->index('conditions', $tableName . '_conditions_gin_index', 'gin');
        });
    }
};

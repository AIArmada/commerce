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
        $tableName = config('inventory.database.tables.reservations', 'inventory_reservations');
        $jsonType = commerce_json_column_type('inventory', 'jsonb');

        Schema::create($tableName, function (Blueprint $table) use ($jsonType): void {
            $table->uuid('id')->primary();
            $table->string('reference');
            $table->string('status')->default('reserved');
            $table->{$jsonType}('line_snapshot');
            $table->nullableUuidMorphs('owner');
            $table->uuid('order_id')->nullable()->index();
            $table->integer('ttl_seconds')->default(900);
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();

            $table->unique(['reference', 'owner_type', 'owner_id'], 'inventory_reservations_ref_owner_unique');
            $table->index('status');
            $table->index('expires_at');
        });

        DB::statement(
            "CREATE UNIQUE INDEX inventory_reservations_ref_global_unique ON {$tableName} (reference) WHERE owner_type IS NULL AND owner_id IS NULL"
        );
    }
};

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
        $tables = config('inventory.database.tables', []);
        $prefix = config('inventory.database.table_prefix', 'inventory_');

        $tableName = $tables['valuation_snapshots'] ?? $prefix . 'valuation_snapshots';

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('location_id')->nullable();
            $table->string('costing_method');
            $table->date('snapshot_date');
            $table->bigInteger('total_quantity');
            $table->bigInteger('total_value_minor');
            $table->bigInteger('average_unit_cost_minor');
            $table->string('currency', 3)->default('MYR');
            $table->integer('sku_count');
            $table->bigInteger('variance_from_previous_minor')->nullable();
            $table->jsonb('breakdown')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->nullableUuidMorphs('owner');
            $table->timestampsTz();

            $table->index(['snapshot_date', 'location_id']);
            $table->index('costing_method');
            $table->index(['owner_type', 'owner_id'], 'inventory_valuation_snapshots_owner_idx');
        });

        DB::statement(
            "CREATE UNIQUE INDEX inventory_valuation_snapshots_identity_unique ON {$tableName} (owner_type, owner_id, location_id, costing_method, currency, snapshot_date) NULLS NOT DISTINCT"
        );
    }
};

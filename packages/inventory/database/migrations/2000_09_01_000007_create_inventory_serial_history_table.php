<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('inventory.database.tables.serial_history', 'inventory_serial_history'), function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->foreignUuid('serial_id');

            $table->string('event_type');
            $table->string('previous_status')->nullable();
            $table->string('new_status')->nullable();

            $table->foreignUuid('from_location_id')->nullable();
            $table->foreignUuid('to_location_id')->nullable();

            $table->nullableUuidMorphs('related_to');
            $table->string('reference')->nullable();

            $table->foreignUuid('user_id')->nullable();
            $table->string('actor_name')->nullable();

            $table->text('notes')->nullable();
            $jsonType = commerce_json_column_type('inventory', 'jsonb');
            $table->{$jsonType}('metadata')->nullable();

            $table->nullableUuidMorphs('owner');

            $table->timestampTz('occurred_at')->useCurrent();
            $table->timestampsTz();

            $table->index('serial_id');
            $table->index('event_type');
            $table->index('occurred_at');
            $table->index('reference');
            $table->index(['serial_id', 'occurred_at'], 'inventory_serial_history_timeline_idx');
            $table->index(['owner_type', 'owner_id'], 'inventory_serial_history_owner_idx');
        });
    }
};

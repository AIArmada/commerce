<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('signals.database.tables.projection_work', 'signal_projection_work'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tracked_property_id');
            $table->nullableUuidMorphs('owner');
            $table->timestampTz('occurred_at');
            $table->timestampTz('session_started_at')->nullable();
            $table->timestampsTz();
            $table->index(['tracked_property_id', 'id']);
            $table->index(['owner_type', 'owner_id', 'id'], 'signal_projection_owner_ready_idx');
        });
    }
};

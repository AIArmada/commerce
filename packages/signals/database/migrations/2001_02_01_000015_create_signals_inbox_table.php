<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('signals.database.tables.inbox', 'signal_inbox'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tracked_property_id');
            $table->nullableUuidMorphs('owner');
            $table->uuid('consent_id')->index();
            $table->string('consent_revision', 64);
            $table->string('ingestion_source', 16);
            $table->string('idempotency_key');
            $table->jsonb('payload')->nullable();
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('available_at');
            $table->timestampTz('processed_at')->nullable();
            $table->uuid('event_id')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->timestampsTz();
            $table->unique(['tracked_property_id', 'ingestion_source', 'idempotency_key'], 'signal_inbox_idem_unique');
            $table->index(['tracked_property_id', 'status', 'available_at', 'id'], 'signal_inbox_ready_idx');
            $table->index(['status', 'available_at', 'id'], 'signal_inbox_global_ready_idx');
            $table->index(['owner_type', 'owner_id', 'status', 'available_at', 'id'], 'signal_inbox_owner_ready_idx');
        });
    }
};

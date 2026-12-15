<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('affiliates.database.tables.conversion_evidence_claim_notifications', 'affiliate_conversion_evidence_claim_notifications'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('event_id')->unique();
            $table->uuid('claim_id');
            $table->nullableUuidMorphs('owner', 'affiliate_cecn_owner_idx');
            $table->string('scope_reference', 191);
            $table->unsignedInteger('version');
            $table->string('action', 32);
            $table->string('status', 32);
            $table->timestampTz('acknowledged_at')->nullable();
            $table->uuid('delivery_token')->nullable();
            $table->timestampTz('delivery_available_at')->nullable();
            $table->unsignedInteger('delivery_attempts')->default(0);
            $table->timestampsTz();

            $table->index(['owner_type', 'owner_id', 'scope_reference', 'acknowledged_at', 'delivery_available_at', 'id'], 'affiliate_cecn_pending_idx');
            $table->unique(['claim_id', 'version'], 'affiliate_cecn_claim_version_idx');
        });
    }
};

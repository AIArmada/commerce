<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('affiliates.database.tables.conversion_evidence_claim_events', 'affiliate_conversion_evidence_claim_events'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('claim_id');
            $table->nullableUuidMorphs('owner', 'affiliate_cece_owner_idx');
            $table->unsignedInteger('version');
            $table->string('action_reference', 191);
            $table->string('terms_hash', 64);
            $table->string('action', 32);
            $table->string('actor_reference', 191);
            $table->string('status', 32);
            $table->string('evidence_reference', 191)->nullable();
            $table->string('reason_code', 64)->nullable();
            $table->unsignedBigInteger('verified_revenue_minor')->nullable();
            $table->string('verified_evidence_hash', 64)->nullable();
            $table->timestampTz('appeal_deadline')->nullable();
            $table->timestampsTz();

            $table->unique(['claim_id', 'version'], 'affiliate_cece_version_unique');
            $table->unique(['claim_id', 'action_reference'], 'affiliate_cece_action_unique');
        });
    }
};

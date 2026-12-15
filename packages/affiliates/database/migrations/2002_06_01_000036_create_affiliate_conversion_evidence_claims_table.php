<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('affiliates.database.tables.conversion_evidence_claims', 'affiliate_conversion_evidence_claims'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner', 'affiliate_cec_owner_idx');
            $table->string('scope_reference', 191);
            $table->string('claimant_reference', 191);
            $table->string('external_reference', 191);
            $table->string('event_type', 64);
            $table->unsignedBigInteger('reported_minor');
            $table->string('currency', 3);
            $table->string('submission_key', 64)->unique('affiliate_cec_submission_unique');
            $table->string('terms_hash', 64);
            $table->timestampTz('response_deadline');
            $table->timestampsTz();
            $table->index(['owner_type', 'owner_id', 'scope_reference', 'id'], 'affiliate_cec_scope_page_idx');
            $table->index(['owner_type', 'owner_id', 'scope_reference', 'claimant_reference', 'id'], 'affiliate_cec_claimant_page_idx');
        });
    }
};

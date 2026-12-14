<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('affiliates.database.tables.program_participation_grants', 'affiliate_program_participation_grants'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('program_id')->index();
            $table->string('program_owner_type');
            $table->string('program_owner_id');
            $table->foreignUuid('affiliate_id')->index();
            $table->string('affiliate_owner_type');
            $table->string('affiliate_owner_id');
            $table->string('scope_reference', 120);
            $table->string('agreement_reference', 120);
            $table->string('operator_reference', 120);
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();

            $table->index(['program_id', 'affiliate_id', 'scope_reference'], 'affiliate_participation_lookup');
        });
    }
};

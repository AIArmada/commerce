<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('affiliates.database.tables.promotion_codes', 'affiliate_promotion_codes'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('affiliate_id')->index();
            $table->uuid('program_id')->index();
            $table->uuid('participation_grant_id')->nullable()->index();
            $table->string('scope_reference', 120);
            $table->string('code', 64);
            $table->boolean('single_use')->default(false);
            $table->string('claimed_event_key', 64)->nullable()->unique();
            $table->string('claimed_redemption_key', 64)->nullable()->unique();
            $table->jsonb('claimed_terms')->nullable();
            $table->string('posting_key', 64)->nullable()->unique();
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();

            $table->unique(['scope_reference', 'code']);
        });
    }
};

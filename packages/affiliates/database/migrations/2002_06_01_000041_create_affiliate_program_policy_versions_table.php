<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $versions = config('affiliates.database.tables.program_policy_versions', 'affiliate_program_policy_versions');
        $acceptances = config('affiliates.database.tables.policy_acceptances', 'affiliate_policy_acceptances');

        Schema::create($versions, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('program_id')->index();
            $table->integer('version_number');
            $table->string('status', 16)->default('draft')->index();
            $table->string('commission_type', 32)->default('percentage');
            $table->integer('commission_value')->default(1000);
            $table->integer('cookie_lifetime_days')->nullable();
            $table->integer('maturity_days')->nullable();
            $table->string('qualification_event', 64)->nullable();
            $table->jsonb('terms_snapshot')->nullable();
            $table->timestampTz('effective_from')->nullable()->index();
            $table->timestampTz('effective_until')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();

            $table->unique(['program_id', 'version_number'], 'affiliate_program_policy_versions_program_version_unique');
            $table->index(['program_id', 'status', 'effective_from'], 'affiliate_program_policy_versions_effective_idx');
        });

        Schema::create($acceptances, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('program_id')->index();
            $table->uuid('policy_version_id')->index();
            $table->uuid('affiliate_id')->index();
            $table->string('accepted_by_type', 191);
            $table->string('accepted_by_id', 191);
            $table->timestampTz('accepted_at');
            $table->string('acceptance_source', 64)->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['policy_version_id', 'affiliate_id'], 'affiliate_policy_acceptances_version_affiliate_unique');
        });
    }
};

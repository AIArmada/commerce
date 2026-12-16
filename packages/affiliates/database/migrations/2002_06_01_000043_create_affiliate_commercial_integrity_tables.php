<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $lines = config('affiliates.database.tables.conversion_lines', 'affiliate_conversion_lines');
        $commitments = config('affiliates.database.tables.budget_commitments', 'affiliate_budget_commitments');
        $decisions = config('affiliates.database.tables.conversion_decisions', 'affiliate_conversion_decisions');
        $discrepancies = config('affiliates.database.tables.reconciliation_discrepancies', 'affiliate_reconciliation_discrepancies');

        Schema::create($lines, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('conversion_id')->index();
            $table->string('order_line_key', 191);
            $table->string('sku')->nullable();
            $table->string('purchasable_type', 191)->nullable();
            $table->string('purchasable_id', 191)->nullable();
            $table->string('category')->nullable();
            $table->integer('quantity')->default(1);
            $table->bigInteger('unit_price_minor')->default(0);
            $table->bigInteger('discount_minor')->default(0);
            $table->bigInteger('tax_minor')->default(0);
            $table->bigInteger('shipping_minor')->default(0);
            $table->bigInteger('basis_minor')->default(0);
            $table->bigInteger('commission_minor')->default(0);
            $table->boolean('is_eligible')->default(true);
            $table->string('exclusion_reason')->nullable();
            $table->bigInteger('net_revenue_minor')->nullable();
            $table->bigInteger('margin_minor')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();

            $table->unique(['conversion_id', 'order_line_key'], 'affiliate_conversion_lines_conversion_key_unique');
        });

        Schema::create($commitments, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('scope_type', 16)->index();
            $table->string('scope_key', 64);
            $table->uuid('program_id')->nullable()->index();
            $table->uuid('affiliate_id')->nullable()->index();
            $table->string('campaign_key')->nullable();
            $table->char('currency', 3);
            $table->date('period_start');
            $table->date('period_end');
            $table->string('period_type', 16);
            $table->uuid('policy_version_id')->nullable()->index();
            $table->integer('policy_version_number')->nullable();
            $table->timestampTz('policy_effective_from')->nullable();
            $table->bigInteger('ceiling_minor')->nullable();
            $table->bigInteger('committed_minor')->default(0);
            $table->bigInteger('released_minor')->default(0);
            $table->bigInteger('count_ceiling')->nullable();
            $table->bigInteger('committed_count')->default(0);
            $table->nullableUuidMorphs('owner');
            $table->timestampsTz();

            $table->unique(['scope_type', 'scope_key', 'currency', 'period_start', 'period_end'], 'affiliate_budget_commitments_scope_period_unique');
        });

        Schema::create($decisions, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('conversion_id')->unique();
            $table->uuid('affiliate_id')->index();
            $table->uuid('program_policy_version_id')->nullable()->index();
            $table->uuid('customer_assignment_id')->nullable()->index();
            $table->string('attribution_reason')->nullable();
            $table->bigInteger('basis_minor')->default(0);
            $table->bigInteger('commission_minor')->default(0);
            $table->char('currency', 3);
            $table->jsonb('applied_rules')->nullable();
            $table->jsonb('excluded_rules')->nullable();
            $table->jsonb('fx_evidence')->nullable();
            $table->jsonb('maturity_evidence')->nullable();
            $table->jsonb('budget_evidence')->nullable();
            $table->jsonb('snapshot')->nullable();
            $table->char('replay_hash', 64);
            $table->nullableUuidMorphs('owner');
            $table->timestampsTz();
        });

        Schema::create($discrepancies, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('kind', 32)->index();
            $table->string('status', 16)->default('open')->index();
            $table->uuid('conversion_id')->nullable()->index();
            $table->uuid('affiliate_id')->nullable()->index();
            $table->string('external_reference', 120)->nullable()->index();
            $table->char('idempotency_key', 64)->unique();
            $table->char('evidence_hash', 64)->index();
            $table->jsonb('expected')->nullable();
            $table->jsonb('actual')->nullable();
            $table->uuid('evidence_claim_id')->nullable()->index();
            $table->timestampTz('resolved_at')->nullable();
            $table->jsonb('resolution')->nullable();
            $table->nullableUuidMorphs('owner');
            $table->timestampsTz();
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = config('affiliates.database.tables.conversions', 'affiliate_conversions');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('affiliate_id')->index();
            $table->string('payer_reference', 120)->index();
            $table->foreignUuid('affiliate_attribution_id')->nullable()->index();
            $table->foreignUuid('affiliate_payout_id')->nullable()->index();
            $table->jsonb('released_payout_ids')->nullable();
            $table->string('affiliate_code', 64)->index();
            $table->uuid('affiliate_program_id')->nullable()->index();
            $table->uuid('participation_grant_id')->nullable()->index();
            $table->uuid('accepted_external_leg_id')->nullable()->index();
            $table->uuid('program_policy_version_id')->nullable()->index();
            $table->uuid('customer_assignment_id')->nullable()->index();
            $table->string('customer_type', 120)->nullable();
            $table->string('customer_id', 191)->nullable();
            $table->uuid('budget_commitment_id')->nullable()->index();
            $table->string('budget_currency', 3)->nullable();
            $table->string('budget_rate', 128)->nullable();
            $table->bigInteger('budget_requested_minor')->default(0);
            $table->integer('budget_requested_count')->default(0);
            $table->bigInteger('budget_reserved_minor')->default(0);
            $table->integer('budget_reserved_count')->default(0);
            $table->bigInteger('budget_committed_minor')->default(0);
            $table->integer('budget_committed_count')->default(0);
            $table->string('subject_type', 64)->nullable();
            $table->string('subject_key')->nullable();
            $table->uuid('subject_id')->nullable();
            $table->string('subject_instance')->nullable();
            $table->string('subject_title_snapshot', 200)->nullable();
            $table->string('voucher_code', 64)->nullable();
            $table->jsonb('commission_override')->nullable();
            $table->jsonb('upline_levels')->nullable();
            $table->string('external_reference', 120)->nullable();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->char('posting_event_key', 64)->nullable();
            $table->char('posting_payload_hash', 64)->nullable();
            $table->integer('posting_allocation_index')->nullable();
            $table->integer('posting_allocation_count')->nullable();
            $table->unique(['posting_event_key', 'posting_allocation_index'], 'affiliate_conversions_posting_allocation_unique');
            $table->string('verified_correction_key', 64)->nullable()->unique('affiliate_conversions_verified_correction_unique');
            $table->string('conversion_type', 64)->nullable();
            $table->string('event_type', 64)->default('purchase')->index();
            $table->foreignUuid('parent_conversion_id')->nullable()->index();
            $table->string('performance_bonus_key', 160)->nullable()->unique();
            $table->bigInteger('subtotal_minor')->default(0);
            $table->bigInteger('commission_minor')->default(0);
            $table->bigInteger('held_minor')->default(0);
            $table->bigInteger('value_minor')->default(0);
            $table->string('commission_currency', 3)->index();
            $table->decimal('commission_rate_to_base', 20, 8)->nullable();
            $table->string('commission_rate_base', 3)->nullable();
            $table->uuid('affiliate_link_id')->nullable()->index();
            $table->uuid('affiliate_promotion_code_id')->nullable()->index();
            $table->string('source_scope', 120)->nullable()->index();
            $table->string('source_ref', 120)->nullable()->index();
            $table->uuid('sharer_user_id')->nullable()->index();
            $table->uuid('actor_user_id')->nullable()->index();
            $table->string('origin', 32)->nullable()->index();
            $table->string('status', 32)->default(config('affiliates.commissions.default_status', 'pending'))->index();
            $table->string('channel')->nullable();
            $table->nullableUuidMorphs('owner');
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('occurred_at')->nullable()->index();
            $table->timestampTz('approved_at')->nullable()->index();
            $table->timestampTz('rejected_at')->nullable();
            $table->timestampTz('reversed_at')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('qualified_at')->nullable();
            $table->timestampTz('mature_at')->nullable()->index();
            $table->timestampsTz();

            $table->index(['affiliate_id', 'status'], 'affiliate_conversions_affiliate_status_idx');
            $table->index(['affiliate_id', 'payer_reference', 'commission_currency', 'status'], 'affiliate_conversions_payer_status_idx');
            $table->index(['status', 'occurred_at'], 'affiliate_conversions_status_date_idx');
            $table->index(['subject_key', 'subject_instance'], 'affiliate_conversions_subject_idx');
            $table->index('external_reference', 'affiliate_conversions_external_ref_idx');
            $table->index(['customer_type', 'customer_id', 'occurred_at'], 'affiliate_conversions_customer_date_idx');
            $table->index('conversion_type', 'affiliate_conversions_type_idx');
            $table->index(['subject_type', 'subject_key'], 'affiliate_conversions_subject_type_idx');
            $table->index(['subject_type', 'subject_id'], 'affiliate_conversions_subject_id_idx');
        });
    }
};

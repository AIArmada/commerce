<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('affiliates.database.tables.payouts', 'affiliate_payouts'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('reference')->unique();
            $table->string('payer_reference', 120)->index();
            $table->uuid('affiliate_payout_operation_id')->nullable()->unique();
            $table->string('external_reference', 160)->nullable()->index();
            $table->string('status', 32)->default('draft')->index();
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->unsignedInteger('conversion_count')->default(0);
            $table->string('currency', 3)->default(config('affiliates.payouts.currency', 'USD'))->index();
            $table->jsonb('metadata')->nullable();
            $table->string('settlement_confirmation_key', 64)->nullable()->unique();
            $table->jsonb('settlement_evidence')->nullable();
            $table->string('payee_type')->nullable()->index();
            $table->uuid('payee_id')->nullable()->index();
            $table->nullableUuidMorphs('owner');
            $table->timestampTz('scheduled_at')->nullable()->index();
            $table->timestampTz('paid_at')->nullable()->index();
            $table->timestampTz('failed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampsTz();

            $table->index(['payee_type', 'payee_id'], 'affiliate_payouts_payee_idx');

            $table->index(['status', 'scheduled_at'], 'affiliate_payouts_pending_idx');
        });
    }
};

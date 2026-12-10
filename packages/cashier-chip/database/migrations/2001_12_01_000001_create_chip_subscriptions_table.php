<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_chip_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->uuidMorphs('billable');
            $table->string('type');
            $table->string('chip_id')->unique();
            $table->string('chip_status');
            $table->string('chip_price')->nullable();
            $table->integer('quantity')->nullable();
            $table->text('recurring_token')->nullable();
            $table->string('billing_interval')->default('month');
            $table->integer('billing_interval_count')->default(1);
            $table->timestampTz('trial_ends_at')->nullable();
            $table->timestampTz('next_billing_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->timestampTz('canceled_at')->nullable();
            $table->timestampTz('paused_at')->nullable();
            $table->timestampTz('past_due_at')->nullable();
            $table->timestampTz('trial_started_at')->nullable();
            $table->timestampTz('renewed_at')->nullable();
            $table->string('coupon_id')->nullable();
            $table->integer('coupon_discount')->nullable();
            $table->string('coupon_duration')->nullable();
            $table->timestampTz('coupon_applied_at')->nullable();
            $table->timestampsTz();

            $table->index(['billable_type', 'billable_id', 'chip_status']);
            $table->index('type');
            $table->index('trial_ends_at');
            $table->index('next_billing_at');
            $table->index('ends_at');
            $table->index('coupon_id');
            $table->index(['billable_type', 'billable_id', 'type'], 'cashier_chip_subscriptions_billable_type_idx');
        });
    }
};

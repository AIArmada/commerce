<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_chip_renewal_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->foreignUuid('subscription_id');
            $table->string('status')->default('claimed')->index();
            $table->integer('amount_minor');
            $table->string('period_key')->nullable();
            $table->string('purchase_id')->nullable();
            $table->string('last_error_code')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->index('subscription_id');
            $table->index(['subscription_id', 'status'], 'cashier_chip_renewal_attempts_subscription_status');
            $table->index('purchase_id');
            $table->index('lease_expires_at');
            $table->unique(['subscription_id', 'period_key'], 'cashier_chip_renewal_attempts_subscription_period_unique');
        });
    }
};

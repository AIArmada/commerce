<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = config('cashier-chip.database.tables.renewal_attempts', 'cashier_chip_renewal_attempts');
        $processedPurchasesTable = config('cashier-chip.database.tables.processed_purchases', 'cashier_chip_processed_purchases');

        Schema::create($tableName, function (Blueprint $table) use ($tableName): void {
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
            $table->index(['subscription_id', 'status'], $tableName . '_subscription_status');
            $table->index('purchase_id');
            $table->index('lease_expires_at');
            $table->unique(['subscription_id', 'period_key'], str_replace(['.', '-', ' '], '_', $tableName) . '_subscription_period_unique');
        });

        Schema::create($processedPurchasesTable, function (Blueprint $table) use ($processedPurchasesTable): void {
            $indexPrefix = str_replace(['.', '-', ' '], '_', $processedPurchasesTable);
            $morphKeyType = (string) config('commerce-support.database.morph_key_type', 'uuid');
            $billableIndex = $indexPrefix . '_billable_idx';

            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');

            if ($morphKeyType === 'ulid') {
                $table->ulidMorphs('billable', $billableIndex);
            } elseif ($morphKeyType === 'uuid') {
                $table->uuidMorphs('billable', $billableIndex);
            } else {
                $table->numericMorphs('billable', $billableIndex);
            }

            $table->string('purchase_id');
            $table->string('event');
            $table->unsignedBigInteger('amount_minor')->default(0);
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['purchase_id', 'event'], $indexPrefix . '_purchase_event_unique');
        });
    }
};

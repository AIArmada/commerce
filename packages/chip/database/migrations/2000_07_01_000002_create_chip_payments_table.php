<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tablePrefix = config('chip.database.table_prefix', 'chip_');

        Schema::create($tablePrefix . 'payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('purchase_id');

            $table->string('payment_type', 16)
                ->default('purchase')
                ->comment('Backed by CHIP payment type values: purchase, refund, payout.');
            $table->boolean('is_outgoing')->default(false);

            $table->unsignedBigInteger('amount');
            $table->string('currency', 3)->default('MYR');
            $table->unsignedBigInteger('net_amount');
            $table->unsignedBigInteger('fee_amount');
            $table->unsignedBigInteger('pending_amount')->default(0);
            $table->bigInteger('pending_unfreeze_on')->nullable();

            $table->text('description')->nullable();
            $table->bigInteger('paid_on')->nullable();
            $table->bigInteger('remote_paid_on')->nullable();

            $table->bigInteger('created_on');
            $table->bigInteger('updated_on');

            $table->nullableUuidMorphs('owner');

            $table->timestampsTz();

            $table->index(['purchase_id', 'payment_type']);
            $table->index(['created_on', 'payment_type']);
            $table->index('paid_on');
        });
    }
};

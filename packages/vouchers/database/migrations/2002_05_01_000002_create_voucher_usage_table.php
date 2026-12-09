<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voucher_usage', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('voucher_id');
            $table->string('idempotency_key', 64)->nullable();
            $table->bigInteger('discount_amount');
            $table->string('currency', 3);
            $table->string('channel')->nullable();
            $table->nullableUuidMorphs('redeemed_by');
            $table->text('notes')->nullable();
            $table->jsonb('target_definition')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('used_at');

            $table->unique(['voucher_id', 'idempotency_key'], 'voucher_usage_idempotency_unique');
            $table->index('channel');
            $table->index('used_at');
            $table->index(['voucher_id', 'used_at']);
            $table->index(['voucher_id', 'redeemed_by_type', 'redeemed_by_id'], 'voucher_usage_per_user_index');
            $table->index('metadata', 'voucher_usage_metadata_gin_index', 'gin');
            $table->index('target_definition', 'voucher_usage_target_definition_gin_index', 'gin');
        });
    }
};

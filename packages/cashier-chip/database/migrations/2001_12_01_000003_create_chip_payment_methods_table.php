<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_chip_payment_methods', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->uuidMorphs('billable');
            $table->text('recurring_token');
            $table->string('type')->nullable();
            $table->string('brand')->nullable();
            $table->string('last_four', 4)->nullable();
            $table->boolean('is_default')->default(false);
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();

            $table->index(['billable_type', 'billable_id', 'is_default'], 'cashier_chip_payment_methods_billable_default_idx');
        });
    }
};

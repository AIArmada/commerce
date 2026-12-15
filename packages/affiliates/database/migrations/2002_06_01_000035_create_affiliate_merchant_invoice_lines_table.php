<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('affiliates.database.tables.merchant_invoice_lines', 'affiliate_merchant_invoice_lines'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('line_key', 64)->unique();
            $table->string('currency', 3);
            $table->bigInteger('eligible_minor');
            $table->bigInteger('claimed_minor')->default(0);
            $table->timestampsTz();
        });
    }
};

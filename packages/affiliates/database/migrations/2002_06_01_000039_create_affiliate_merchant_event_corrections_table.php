<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('affiliates.database.tables.merchant_event_corrections', 'affiliate_merchant_event_corrections'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('identity_key', 64)->unique();
            $table->string('reference_key', 64)->unique();
            $table->string('original_identity_key', 64)->index();
            $table->string('terms_hash', 64);
            $table->string('route', 32);
            $table->timestampsTz();
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('affiliates.database.tables.merchant_event_postings', 'affiliate_merchant_event_postings'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('commercial_key', 64)->unique();
            $table->string('identity_key', 64)->unique();
            $table->string('route', 32);
            $table->string('service_approval_hash', 64)->nullable();
            $table->timestampsTz();
        });
    }
};

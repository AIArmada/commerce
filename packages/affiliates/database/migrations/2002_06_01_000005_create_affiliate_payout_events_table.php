<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('affiliates.database.tables.payout_events', 'affiliate_payout_events'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('affiliate_payout_id')->index();
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32)->index();
            $table->jsonb('metadata')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index('created_at');
        });
    }
};

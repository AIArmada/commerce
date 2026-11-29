<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('rewards.database.tables.budget_buckets', 'reward_budget_buckets'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('program_id')->index();
            $table->char('currency', 3);
            $table->bigInteger('funded_minor')->default(0);
            $table->bigInteger('reserved_minor')->default(0);
            $table->bigInteger('net_spent_minor')->default(0);
            $table->timestampsTz();

            $table->unique(['program_id', 'currency']);
        });
    }
};

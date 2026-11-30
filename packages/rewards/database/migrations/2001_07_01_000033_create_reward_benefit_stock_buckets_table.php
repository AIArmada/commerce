<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('rewards.database.tables.benefit_stock_buckets', 'reward_benefit_stock_buckets'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('item_id')->unique();
            $table->bigInteger('reserved_units')->default(0);
            $table->bigInteger('consumed_units')->default(0);
            $table->bigInteger('restocked_units')->default(0);
            $table->timestampsTz();
        });
    }
};

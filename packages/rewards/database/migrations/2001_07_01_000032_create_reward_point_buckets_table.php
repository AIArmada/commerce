<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('rewards.database.tables.point_buckets', 'reward_point_buckets'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('owner_scope', 64)->default('global');
            $table->string('recipient_type', 64);
            $table->foreignUuid('recipient_id');
            $table->string('family_key', 64);
            $table->string('unit', 16);
            $table->unsignedBigInteger('credited_points')->default(0);
            $table->unsignedInteger('seq')->default(0);
            $table->timestampsTz();

            $table->unique(
                ['owner_scope', 'recipient_type', 'recipient_id', 'family_key', 'unit'],
                'reward_point_buckets_recipient_family_unit_unique'
            );
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('events.database.tables.event_series_rules', 'event_series_rules'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('event_series_id')->index();
            $table->string('rule_type')->index();
            $table->string('operator')->index();
            $table->string('value')->nullable();
            $table->jsonb('value_json')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();
        });
    }
};

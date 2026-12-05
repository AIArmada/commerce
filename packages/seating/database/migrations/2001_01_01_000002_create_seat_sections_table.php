<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('seating.database.tables.seat_sections', 'seat_sections'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->uuid('seat_map_id')->index();
            $table->string('name');
            $table->string('code');
            $table->integer('sort_order')->default(0);
            $table->integer('capacity');
            $table->string('color')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();
        });
    }
};

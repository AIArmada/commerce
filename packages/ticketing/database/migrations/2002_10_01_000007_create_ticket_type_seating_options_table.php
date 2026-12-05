<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('ticketing.database.tables.ticket_type_seating_options', 'ticket_type_seating_options'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('ticket_type_id')->index();
            $table->uuid('seat_section_id')->nullable()->index();
            $table->string('seat_category')->nullable()->index();
            $table->integer('included_quantity')->nullable();
            $table->integer('allowed_quantity')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->nullableUuidMorphs('owner');
            $table->timestampsTz();
            $table->foreign('seat_section_id')->references('id')->on(config('seating.database.tables.seat_sections', 'seat_sections'))->restrictOnDelete();
        });
    }
};

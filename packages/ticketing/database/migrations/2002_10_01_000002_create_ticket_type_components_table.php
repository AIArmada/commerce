<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('ticketing.database.tables.ticket_type_components', 'ticket_type_components'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('parent_ticket_type_id')->index();
            $table->uuid('component_ticket_type_id')->index();
            $table->integer('quantity')->default(1);
            $table->jsonb('metadata')->nullable();
            $table->nullableUuidMorphs('owner');
            $table->timestampsTz();

            $table->unique(['parent_ticket_type_id', 'component_ticket_type_id'], 'ticket_type_components_pair_unique');
        });
    }
};

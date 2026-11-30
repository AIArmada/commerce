<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = (string) config('events.database.tables.event_organizers', 'event_organizers');

        $jsonType = commerce_json_column_type('events', 'jsonb');

        Schema::create($tableName, function (Blueprint $table) use ($jsonType, $tableName): void {
            $table->uuid('id')->primary();
            $table->string('owner_type')->nullable()->index();
            $table->string('owner_id')->nullable()->index();
            $table->string('name');
            $table->string('owner_scope', 64)->default('global');
            $table->string('slug');
            $table->text('bio')->nullable();
            $table->string('status')->default('active')->index();
            $table->string('visibility')->default('public')->index();
            $table->unsignedInteger('sort_order')->default(0);
            $table->{$jsonType}('metadata')->nullable();
            $table->timestampsTz();
            $table->unique(['owner_scope', 'slug'], $tableName . '_owner_slug_unique');
        });
    }
};

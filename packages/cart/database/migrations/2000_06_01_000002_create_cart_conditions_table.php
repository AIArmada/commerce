<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conditions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('owner_scope')->default('global');

            $table->string('name');
            $table->string('display_name')->nullable();
            $table->text('description')->nullable();

            $table->string('type');
            $table->string('target');
            $table->jsonb('target_definition');
            $table->string('value');

            $table->string('operator')->nullable();
            $table->boolean('is_charge')->default(false);
            $table->boolean('is_dynamic')->default(false);
            $table->boolean('is_discount')->default(false);
            $table->boolean('is_percentage')->default(false);
            $table->string('parsed_value')->nullable();

            $table->integer('order')->default(0);
            $table->jsonb('attributes')->nullable();
            $table->jsonb('rules')->nullable();

            $table->boolean('is_global')->default(false);
            $table->boolean('is_active')->default(false);

            $table->nullableUuidMorphs('owner');

            $table->timestampTz('deactivated_at')->nullable();
            $table->timestampsTz();

            $table->unique(['owner_scope', 'name']);

            $table->index(['type', 'is_active']);
            $table->index(['target', 'is_active']);
            $table->index('is_charge');
            $table->index('is_discount');
            $table->index('is_percentage');
            $table->index('is_dynamic');
            $table->index('is_global');
            $table->index('order');
            $table->index('deactivated_at');
            $table->index('attributes', 'conditions_attributes_gin_index', 'gin');
            $table->index('rules', 'conditions_rules_gin_index', 'gin');
            $table->index('target_definition', 'conditions_target_definition_gin_index', 'gin');
        });
    }
};

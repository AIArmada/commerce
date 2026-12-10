<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_attributes', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->nullableUuidMorphs('owner');

            $table->string('code');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('type')->default('text');

            $table->jsonb('validation')->nullable();
            $table->jsonb('options')->nullable();

            $table->boolean('is_required')->default(false);
            $table->boolean('is_filterable')->default(false);
            $table->boolean('is_searchable')->default(false);
            $table->boolean('is_comparable')->default(false);
            $table->boolean('is_visible_on_front')->default(true);

            $table->unsignedInteger('position')->default(0);
            $table->string('suffix')->nullable();
            $table->string('placeholder')->nullable();
            $table->string('help_text')->nullable();

            $table->text('default_value')->nullable();

            $table->timestampsTz();

            $table->index(['type', 'is_filterable']);
            $table->index(['is_searchable']);
            $table->index('position');
        });

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_attributes_code_owner_unique" ON "product_attributes" ("owner_type", "owner_id", "code") WHERE "owner_type" IS NOT NULL AND "owner_id" IS NOT NULL AND "code" IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_attributes_code_global_unique" ON "product_attributes" ("code") WHERE "owner_type" IS NULL AND "owner_id" IS NULL AND "code" IS NOT NULL');
    }
};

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
        Schema::create('product_attribute_sets', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->nullableUuidMorphs('owner');

            $table->string('name');
            $table->string('code');
            $table->text('description')->nullable();
            $table->boolean('is_default')->default(false);
            $table->unsignedInteger('position')->default(0);

            $table->timestampsTz();

            $table->index(['is_default', 'position']);
        });

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_attribute_sets_code_owner_unique" ON "product_attribute_sets" ("owner_type", "owner_id", "code") WHERE "owner_type" IS NOT NULL AND "owner_id" IS NOT NULL AND "code" IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_attribute_sets_code_global_unique" ON "product_attribute_sets" ("code") WHERE "owner_type" IS NULL AND "owner_id" IS NULL AND "code" IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_attribute_sets_default_owner_unique" ON "product_attribute_sets" ("owner_type", "owner_id") WHERE "is_default" = TRUE AND "owner_type" IS NOT NULL AND "owner_id" IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_attribute_sets_default_global_unique" ON "product_attribute_sets" ("is_default") WHERE "is_default" = TRUE AND "owner_type" IS NULL AND "owner_id" IS NULL');
    }
};

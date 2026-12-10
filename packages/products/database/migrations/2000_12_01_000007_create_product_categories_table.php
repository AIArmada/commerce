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
        Schema::create('product_categories', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->nullableUuidMorphs('owner');

            $table->foreignUuid('parent_id')->nullable();

            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();

            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_featured')->default(false);
            $table->string('status')->default('active');
            $table->string('visibility')->default('catalog');
            $table->timestampTz('hidden_at')->nullable();
            $table->timestampTz('archived_at')->nullable();

            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();

            $table->jsonb('metadata')->nullable();

            $table->timestampsTz();

            $table->index('parent_id');
            $table->index('status');
            $table->index('hidden_at');
        });

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_categories_identity_owner_root_unique" ON "product_categories" ("owner_type", "owner_id", "slug") WHERE "owner_type" IS NOT NULL AND "owner_id" IS NOT NULL AND "parent_id" IS NULL AND "slug" IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_categories_identity_owner_child_unique" ON "product_categories" ("owner_type", "owner_id", "parent_id", "slug") WHERE "owner_type" IS NOT NULL AND "owner_id" IS NOT NULL AND "parent_id" IS NOT NULL AND "slug" IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_categories_identity_global_root_unique" ON "product_categories" ("slug") WHERE "owner_type" IS NULL AND "owner_id" IS NULL AND "parent_id" IS NULL AND "slug" IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "product_categories_identity_global_child_unique" ON "product_categories" ("parent_id", "slug") WHERE "owner_type" IS NULL AND "owner_id" IS NULL AND "parent_id" IS NOT NULL AND "slug" IS NOT NULL');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cart_snapshots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('identifier');
            $table->string('instance')->default('default');
            $table->string('owner_scope', 191)->default('global');
            $table->nullableUuidMorphs('owner');
            $table->unsignedInteger('items_count')->default(0);
            $table->unsignedInteger('quantity')->default(0);
            $table->unsignedBigInteger('subtotal')->default(0);
            $table->unsignedBigInteger('total')->default(0);
            $table->unsignedBigInteger('savings')->default(0);
            $table->string('currency', 3)->default((string) config('cart.money.default_currency', 'MYR'));
            $table->jsonb('items')->nullable();
            $table->jsonb('conditions')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('last_activity_at')->nullable();
            $table->timestampTz('checkout_started_at')->nullable();
            $table->timestampTz('checkout_abandoned_at')->nullable();
            $table->timestampsTz();

            $table->unique(['owner_scope', 'identifier', 'instance'], 'cart_snapshots_owner_scope_identifier_instance_unique');
            $table->index('identifier');
            $table->index('instance');
            $table->index('owner_scope', 'cart_snapshots_owner_scope_index');
            $table->index('items_count');
            $table->index('quantity');
            $table->index('subtotal');
            $table->index('total');
            $table->index('savings');
            $table->index('last_activity_at');
            $table->index('checkout_started_at');
            $table->index('checkout_abandoned_at');
            $table->index('created_at');
            $table->index('updated_at');

            $table->index('items', 'cart_snapshots_items_gin_index', 'gin');
            $table->index('conditions', 'cart_snapshots_conditions_gin_index', 'gin');
            $table->index('metadata', 'cart_snapshots_metadata_gin_index', 'gin');
        });
    }
};

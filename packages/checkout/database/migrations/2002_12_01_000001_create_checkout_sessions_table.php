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
        $tableName = $this->getTableName();
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->string('cart_id')->index();
            $table->foreignUuid('customer_id')->nullable()->index();
            $table->nullableUuidMorphs('billable');
            $table->foreignUuid('order_id')->nullable()->index();
            $table->string('payment_id')->nullable()->index();

            $table->nullableUuidMorphs('owner');

            $table->string('status')->default('pending')->index();
            $table->string('current_step')->nullable();
            $table->string('error_message')->nullable();

            $table->jsonb('cart_snapshot')->nullable();
            $table->jsonb('step_states')->nullable();

            $table->jsonb('shipping_data')->nullable();
            $table->jsonb('billing_data')->nullable();

            $table->jsonb('pricing_data')->nullable();
            $table->jsonb('discount_data')->nullable();
            $table->jsonb('tax_data')->nullable();
            $table->jsonb('payment_data')->nullable();

            $table->string('payment_redirect_url', 2048)->nullable();
            $table->unsignedSmallInteger('payment_attempts')->default(0);

            $table->string('selected_shipping_method')->nullable();
            $table->string('selected_payment_gateway')->nullable();

            $table->unsignedBigInteger('subtotal')->default(0);
            $table->unsignedBigInteger('discount_total')->default(0);
            $table->unsignedBigInteger('shipping_total')->default(0);
            $table->unsignedBigInteger('tax_total')->default(0);
            $table->unsignedBigInteger('grand_total')->default(0);
            $table->string('currency', 3)->default('MYR');

            $table->timestampTz('expires_at')->nullable()->index();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable()->index();
            $table->timestampTz('payment_failed_at')->nullable();
            $table->timestampsTz();

            $table->index(['owner_type', 'owner_id', 'cart_id', 'created_at', 'id'], 'checkout_sessions_owner_cart_latest_idx');
            $table->index(['status', 'created_at']);
            $table->index(['customer_id', 'status']);
        });

        $connection = DB::connection();
        $table = $connection->getQueryGrammar()->wrapTable($tableName);
        $connection->statement(
            "CREATE INDEX checkout_sessions_event_intent_idx ON {$table} ((payment_data->'event_checkout'->>'idempotency_key'), (payment_data->'checkout_actor'->>'type'), (payment_data->'checkout_actor'->>'id'), owner_type, owner_id) WHERE (payment_data->'event_checkout'->>'idempotency_key') IS NOT NULL",
        );
    }

    private function getTableName(): string
    {
        $tables = config('checkout.database.tables', []);
        $prefix = config('checkout.database.table_prefix', '');

        return $tables['checkout_sessions'] ?? $prefix . 'checkout_sessions';
    }
};

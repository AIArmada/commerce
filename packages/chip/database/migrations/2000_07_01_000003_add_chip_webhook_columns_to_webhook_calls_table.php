<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! config('chip.webhooks.enabled', true)) {
            return;
        }

        if (! Schema::hasTable('webhook_calls')) {
            return;
        }

        $jsonType = (string) commerce_json_column_type('chip', 'jsonb');

        Schema::table('webhook_calls', function (Blueprint $table) use ($jsonType): void {
            $table->string('title', 100)->nullable();

            $table->{$jsonType}('events')->nullable();

            $table->string('callback', 500)->nullable();

            $table->text('public_key')->nullable();

            $table->text('signature')->nullable();

            $table->boolean('verified')->default(false);

            $table->boolean('processed')->default(false);

            $table->text('last_error')->nullable();

            $table->decimal('processing_time_ms', 10, 3)->nullable();

            $table->bigInteger('created_on')->nullable();

            $table->bigInteger('updated_on')->nullable();

            $table->index(['owner_type', 'owner_id', 'created_at'], 'webhook_calls_owner_created_at_idx');
            $table->index(['name', 'created_at'], 'webhook_calls_name_created_at_idx');
            $table->index(['status', 'retry_count'], 'webhook_calls_status_retry_count_idx');
        });
    }
};

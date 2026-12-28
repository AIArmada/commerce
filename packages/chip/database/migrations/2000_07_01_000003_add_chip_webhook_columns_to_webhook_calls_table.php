<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('webhook_calls')) {
            throw new RuntimeException('The webhook_calls table must exist before running the CHIP webhook migration.');
        }

        $hasTitle = Schema::hasColumn('webhook_calls', 'title');
        $hasEvents = Schema::hasColumn('webhook_calls', 'events');
        $hasCallback = Schema::hasColumn('webhook_calls', 'callback');
        $hasPublicKey = Schema::hasColumn('webhook_calls', 'public_key');
        $hasSignature = Schema::hasColumn('webhook_calls', 'signature');
        $hasVerified = Schema::hasColumn('webhook_calls', 'verified');
        $hasProcessed = Schema::hasColumn('webhook_calls', 'processed');
        $hasLastError = Schema::hasColumn('webhook_calls', 'last_error');
        $hasProcessingTime = Schema::hasColumn('webhook_calls', 'processing_time_ms');
        $hasCreatedOn = Schema::hasColumn('webhook_calls', 'created_on');
        $hasUpdatedOn = Schema::hasColumn('webhook_calls', 'updated_on');
        $hasOwnerCreatedIndex = Schema::hasIndex('webhook_calls', 'webhook_calls_owner_created_at_idx');
        $hasNameCreatedIndex = Schema::hasIndex('webhook_calls', 'webhook_calls_name_created_at_idx');
        $hasStatusRetryIndex = Schema::hasIndex('webhook_calls', 'webhook_calls_status_retry_count_idx');

        Schema::table('webhook_calls', function (Blueprint $table) use (
            $hasTitle,
            $hasEvents,
            $hasCallback,
            $hasPublicKey,
            $hasSignature,
            $hasVerified,
            $hasProcessed,
            $hasLastError,
            $hasProcessingTime,
            $hasCreatedOn,
            $hasUpdatedOn,
            $hasOwnerCreatedIndex,
            $hasNameCreatedIndex,
            $hasStatusRetryIndex,
        ): void {
            if (! $hasTitle) {
                $table->string('title', 100)->nullable();
            }

            if (! $hasEvents) {
                $table->jsonb('events')->nullable();
            }

            if (! $hasCallback) {
                $table->string('callback', 500)->nullable();
            }

            if (! $hasPublicKey) {
                $table->text('public_key')->nullable();
            }

            if (! $hasSignature) {
                $table->text('signature')->nullable();
            }

            if (! $hasVerified) {
                $table->boolean('verified')->default(false);
            }

            if (! $hasProcessed) {
                $table->boolean('processed')->default(false);
            }

            if (! $hasLastError) {
                $table->text('last_error')->nullable();
            }

            if (! $hasProcessingTime) {
                $table->decimal('processing_time_ms', 10, 3)->nullable();
            }

            if (! $hasCreatedOn) {
                $table->bigInteger('created_on')->nullable();
            }

            if (! $hasUpdatedOn) {
                $table->bigInteger('updated_on')->nullable();
            }

            if (! $hasOwnerCreatedIndex) {
                $table->index(['owner_type', 'owner_id', 'created_at'], 'webhook_calls_owner_created_at_idx');
            }

            if (! $hasNameCreatedIndex) {
                $table->index(['name', 'created_at'], 'webhook_calls_name_created_at_idx');
            }

            if (! $hasStatusRetryIndex) {
                $table->index(['status', 'retry_count'], 'webhook_calls_status_retry_count_idx');
            }
        });
    }
};

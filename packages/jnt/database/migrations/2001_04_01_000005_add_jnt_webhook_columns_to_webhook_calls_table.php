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
            throw new RuntimeException('The webhook_calls table must exist before running the J&T webhook migration.');
        }

        $hasOrderId = Schema::hasColumn('webhook_calls', 'order_id');
        $hasTrackingNumber = Schema::hasColumn('webhook_calls', 'tracking_number');
        $hasOrderReference = Schema::hasColumn('webhook_calls', 'order_reference');
        $hasDigest = Schema::hasColumn('webhook_calls', 'digest');
        $hasProcessingStatus = Schema::hasColumn('webhook_calls', 'processing_status');
        $hasProcessingError = Schema::hasColumn('webhook_calls', 'processing_error');

        $hasOrderIdIndex = Schema::hasIndex('webhook_calls', ['order_id']);
        $hasTrackingNumberIndex = Schema::hasIndex('webhook_calls', ['tracking_number']);
        $hasOrderReferenceIndex = Schema::hasIndex('webhook_calls', ['order_reference']);
        $hasProcessingStatusIndex = Schema::hasIndex('webhook_calls', ['processing_status']);
        $hasPendingIndex = Schema::hasIndex('webhook_calls', ['processing_status', 'created_at']);

        Schema::table('webhook_calls', function (Blueprint $table) use (
            $hasOrderId,
            $hasTrackingNumber,
            $hasOrderReference,
            $hasDigest,
            $hasProcessingStatus,
            $hasProcessingError,
            $hasOrderIdIndex,
            $hasTrackingNumberIndex,
            $hasOrderReferenceIndex,
            $hasProcessingStatusIndex,
            $hasPendingIndex,
        ): void {
            if (! $hasOrderId) {
                $table->foreignUuid('order_id')->nullable();
            }

            if (! $hasTrackingNumber) {
                $table->string('tracking_number', 30)->nullable();
            }

            if (! $hasOrderReference) {
                $table->string('order_reference', 50)->nullable();
            }

            if (! $hasDigest) {
                $table->string('digest', 255)->nullable();
            }

            if (! $hasProcessingStatus) {
                $table->string('processing_status', 32)->default('pending');
            }

            if (! $hasProcessingError) {
                $table->text('processing_error')->nullable();
            }

            if (! $hasOrderIdIndex) {
                $table->index('order_id');
            }

            if (! $hasTrackingNumberIndex) {
                $table->index('tracking_number');
            }

            if (! $hasOrderReferenceIndex) {
                $table->index('order_reference');
            }

            if (! $hasProcessingStatusIndex) {
                $table->index('processing_status');
            }

            if (! $hasPendingIndex) {
                $table->index(['processing_status', 'created_at'], 'jnt_webhook_calls_pending_idx');
            }
        });
    }
};

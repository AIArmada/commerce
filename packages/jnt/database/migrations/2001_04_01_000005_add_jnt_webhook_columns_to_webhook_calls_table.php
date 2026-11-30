<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! config('jnt.webhooks.enabled', true)) {
            return;
        }

        $table = (string) config('jnt.database.tables.webhook_calls', 'webhook_calls');

        if (! Schema::hasTable($table)) {
            return;
        }

        Schema::table($table, function (Blueprint $table): void {
            $tableName = $table->getTable();

            if (! Schema::hasColumn($tableName, 'order_id')) {
                $table->foreignUuid('order_id')->nullable()->index();
            }

            if (! Schema::hasColumn($tableName, 'tracking_number')) {
                $table->string('tracking_number', 30)->nullable()->index();
            }

            if (! Schema::hasColumn($tableName, 'order_reference')) {
                $table->string('order_reference', 50)->nullable()->index();
            }

            if (! Schema::hasColumn($tableName, 'digest')) {
                $table->string('digest', 255)->nullable();
            }

            if (! Schema::hasColumn($tableName, 'processing_status')) {
                $table->string('processing_status', 32)->default('pending')->index();
            }

            if (! Schema::hasColumn($tableName, 'processing_error')) {
                $table->text('processing_error')->nullable();
            }

            $this->addIndexIfMissing($table, ['processing_status', 'created_at'], 'jnt_webhook_calls_pending_idx');
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function addIndexIfMissing(Blueprint $table, array $columns, string $name): void
    {
        if (! Schema::hasIndex($table->getTable(), $name)) {
            $table->index($columns, $name);
        }
    }
};
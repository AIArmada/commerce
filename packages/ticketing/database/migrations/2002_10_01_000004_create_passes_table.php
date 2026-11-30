<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $jsonType = commerce_json_column_type('ticketing', 'json');

        $tableName = config('ticketing.database.tables.passes', 'ticket_passes');
        $connection = Schema::getConnection();
        $grammar = $connection->getQueryGrammar();
        $driver = $connection->getDriverName();

        Schema::create($tableName, function (Blueprint $table) use ($jsonType, $tableName, $grammar, $driver): void {
            $table->uuid('id')->primary();
            $table->uuid('ticketable_id');
            $table->string('ticketable_type');
            $table->uuid('ticket_type_id')->nullable()->index();
            $table->string('pass_no')->unique();
            $table->string('qr_code')->nullable()->unique();
            $table->string('barcode')->nullable()->unique();
            $table->string('status')->index();
            $table->timestampTz('issued_at')->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('voided_at')->nullable();
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('expired_at')->nullable();
            $table->timestampTz('transfer_expires_at')->nullable()->index();
            $table->text('status_reason')->nullable();
            $table->{$jsonType}('metadata')->nullable();
            $table->nullableUuidMorphs('owner');
            $table->string('registration_type')->nullable();
            $table->foreignUuid('registration_id')->nullable()->index();
            $table->index(['registration_type', 'registration_id']);
            $table->uuid('occurrence_id')->nullable()->index();
            $table->uuid('session_id')->nullable()->index();
            $table->timestampsTz();

            $table->index(['ticketable_id', 'ticketable_type']);

            if (in_array($driver, ['pgsql', 'sqlite'], true)) {
                $table->rawIndex('(' . $grammar->wrap('metadata->order_id') . ')', $tableName . '_order_id_idx');
                $table->rawIndex('(' . $grammar->wrap('metadata->order_item_id') . ')', $tableName . '_order_item_id_idx');
            }
        });
    }
};

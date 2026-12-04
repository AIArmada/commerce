<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tablePrefix = config('chip.database.table_prefix', 'chip_');

        Schema::create($tablePrefix . 'bank_accounts', function (Blueprint $table): void {
            $table->integer('id')->primary(); // API uses integer IDs, not UUIDs

            $table->string('account_number');
            $table->string('bank_code', 10)
                ->comment('Expected CHIP bank codes such as MBBEMYKL, HLBBMYKL, etc.');
            $table->string('name');

            $table->string('status', 16)
                ->default('pending')
                ->comment('Backed by AIArmada\\Chip\\Enums\\BankAccountStatus enum.');
            $table->integer('group_id')->nullable();
            $table->string('reference');

            $table->boolean('is_debiting_account')->default(false);
            $table->boolean('is_crediting_account')->default(false);

            $table->timestampTz('created_at');
            $table->timestampTz('updated_at');
            $table->timestampTz('deleted_at')->nullable();

            $table->text('rejection_reason')->nullable();

            $table->nullableUuidMorphs('owner');

            $table->index(['bank_code', 'account_number']);
            $table->index(['status', 'created_at']);
            $table->index('group_id');
            $table->index('reference');
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chip_send_instructions', function (Blueprint $table): void {
            $table->integer('id')->primary(); // API uses integer IDs, not UUIDs
            $table->integer('bank_account_id');

            $table->string('amount');
            $table->string('email');
            $table->text('description');
            $table->string('reference');
            $table->boolean('send_recipient_receipt')->default(false);

            $table->string('state', 24)
                ->default('received')
                ->comment('Backed by AIArmada\\Chip\\Contracts\\SendInstructionState enum.');

            $table->string('receipt_url')->nullable();
            $table->string('slug')->nullable();

            $table->timestampTz('created_at');
            $table->timestampTz('updated_at');

            $table->nullableUuidMorphs('owner');

            $table->index(['state', 'created_at']);
            $table->index('bank_account_id');
            $table->index('reference');
            $table->index('email');
        });
    }
};

<?php

declare(strict_types=1);

use AIArmada\Addressing\Support\AddressingTableResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(AddressingTableResolver::resolve('postal_codes'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('country_code', 2)->index();
            $table->string('code', 20);
            $table->boolean('is_active')->default(true);
            $table->jsonb('metadata')->nullable();
            $table->timestamps();
            $table->unique(['country_code', 'code']);
        });
    }
};

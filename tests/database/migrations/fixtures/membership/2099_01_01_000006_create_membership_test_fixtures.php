<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('email_verified_at')->nullable();
        });

        Schema::dropIfExists('test_subjects');
        Schema::create('test_subjects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });

        Schema::dropIfExists('test_subject_members');
        Schema::create('test_subject_members', function (Blueprint $table): void {
            $table->foreignUuid('test_subject_id');
            $table->foreignUuid('user_id');
            $table->string('role')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->timestamps();

            $table->primary(['test_subject_id', 'user_id']);
        });
    }
};

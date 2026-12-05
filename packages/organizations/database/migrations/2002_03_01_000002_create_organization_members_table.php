<?php

declare(strict_types=1);

use AIArmada\Membership\Enums\MemberRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = (string) config('organizations.database.tables.members', 'organization_members');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->index();
            $table->foreignUuid('user_id')->index();
            $table->string('role')->index();
            $table->timestampTz('joined_at')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'user_id'], 'organization_members_organization_user_unique');
            $table->index(['organization_id', 'role'], 'organization_members_organization_role_index');
        });

        $connection = DB::connection();
        $table = $connection->getQueryGrammar()->wrapTable($tableName);
        $ownerRole = $connection->getPdo()->quote(MemberRole::Owner->spatieRoleName());

        if ($ownerRole === false) {
            throw new RuntimeException('Unable to quote the configured membership owner role.');
        }

        $connection->statement("CREATE UNIQUE INDEX organization_members_single_owner_unique ON {$table} (organization_id) WHERE role = {$ownerRole}");
    }
};

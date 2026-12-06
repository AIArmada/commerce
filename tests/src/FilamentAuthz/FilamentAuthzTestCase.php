<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\FilamentAuthz;

use AIArmada\Authz\Features\Authorization\Support\AuthzScopeTeamResolver;
use AIArmada\Commerce\Tests\FilamentTestCase as BaseTestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

abstract class FilamentAuthzTestCase extends BaseTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('permission.team_resolver', AuthzScopeTeamResolver::class);

        $app['config']->set('authz.scopes.enabled', true);
        $app['config']->set('filament-authz.scoped_to_tenant', true);
    }

    protected function defineFixtureMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations/fixtures/users');
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations/fixtures/permissions');
    }

    protected function setUpDatabase(): void
    {
        Schema::dropIfExists('authz_scopes');

        Schema::create('authz_scopes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('scopeable_type');
            $table->uuid('scopeable_id');
            $table->string('label')->nullable();
            $table->timestamps();

            $table->unique(['scopeable_type', 'scopeable_id']);
        });
    }
}

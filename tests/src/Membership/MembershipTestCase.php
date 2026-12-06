<?php

declare(strict_types=1);

namespace AIArmada\Membership\Tests;

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\TestCase as BaseTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\MembershipServiceProvider;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Models\MembershipInvitation;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\DefaultTeamResolver;
use Spatie\Permission\PermissionRegistrar;

abstract class MembershipTestCase extends BaseTestCase
{
    /**
     * Create a pending invitation through its lifecycle API.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function createInvitation(array $attributes = [], ?string $rawToken = null): MembershipInvitation
    {
        $expiresAt = $attributes['expires_at'] ?? null;

        if ($expiresAt !== null && ! $expiresAt instanceof CarbonInterface) {
            $expiresAt = CarbonImmutable::parse((string) $expiresAt);
        }

        unset($attributes['expires_at']);

        $attributes['channel'] ??= 'email';

        $invitation = new MembershipInvitation;
        $invitation->fill($attributes);
        $invitation->issue($rawToken ?? bin2hex(random_bytes(32)), $expiresAt);
        $invitation->save();

        return $invitation;
    }

    /**
     * Create an application with explicit lifecycle attributes.
     *
     * Lifecycle fields are not mass-assignable, so fixtures bypass the guard
     * the same way the package actions do internally.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function createMembershipApplication(array $attributes = []): MembershipApplication
    {
        return MembershipApplication::unguarded(
            fn (): MembershipApplication => MembershipApplication::query()->create($attributes)
        );
    }

    protected function withMembershipOwner(callable $callback): mixed
    {
        $owner = User::query()
            ->where('email', 'default-owner@example.com')
            ->first()
            ?? OwnerContext::resolve();

        return OwnerContext::withOwner(
            $owner,
            $callback,
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('permission.team_resolver', DefaultTeamResolver::class);
        app()->forgetInstance(PermissionRegistrar::class);
        app(PermissionRegistrar::class);
        request()->attributes->remove(OwnerContext::REQUEST_KEY);
        Model::clearBootedModels();
        AddMemberAction::flushPivotIdColumnCache();
    }

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), MembershipServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('membership.owner', [
            'enabled' => true,
            'include_global' => false,
            'auto_assign_on_create' => true,
            'owner_type_column' => 'owner_type',
            'owner_id_column' => 'owner_id',
        ]);
        $app['config']->set('permission.team_resolver', DefaultTeamResolver::class);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/membership/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations/fixtures/membership');
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Chip;

use AIArmada\Chip\ChipServiceProvider;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\LazyDefaultOwnerResolver;
use AIArmada\Commerce\Tests\Support\RefreshPostgresDatabase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\CommerceSupport\Features\Webhooks\Api\StoreWebhookCall;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookCallRecord;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\SupportServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelData\LaravelDataServiceProvider;
use Spatie\LaravelSettings\LaravelSettingsServiceProvider;

abstract class ChipDatabaseTestCase extends ChipContainerTestCase
{
    use RefreshPostgresDatabase;

    protected function getPackageProviders($app): array
    {
        return [
            LaravelDataServiceProvider::class,
            LaravelSettingsServiceProvider::class,
            SupportServiceProvider::class,
            ChipServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('app.env', 'testing');
        $app['config']->set('app.url', 'http://localhost');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $this->postgresConfiguration());
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('activitylog.default_auth_driver', null);
        $app['config']->set('activitylog.enabled', false);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/chip/database/migrations');

        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations/fixtures/users');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Model::reguard();

        app()->instance(OwnerResolverInterface::class, new LazyDefaultOwnerResolver);
    }

    /** @param array<string, mixed> $attributes */
    protected function storeChipWebhook(array $attributes): WebhookCallRecord
    {
        $attributes['url'] ??= (string) ($attributes['callback'] ?? '');

        if (! isset($attributes['owner_type']) && ! isset($attributes['owner_id'])) {
            $scope = OwnerScopeConfigFactory::fromConfig('chip.owner');
            $owner = $scope->enabled ? OwnerContext::resolveConfigured($scope) : null;

            if ($owner !== null && $scope->autoAssignOnCreate) {
                $attributes['owner_type'] = $owner->getMorphClass();
                $attributes['owner_id'] = (string) $owner->getKey();
            }
        }

        return app(StoreWebhookCall::class)->store('chip.webhook', $attributes);
    }

    protected function findChipWebhook(int $id): ?WebhookCallRecord
    {
        [$ownerType, $ownerId, $includeGlobal] = $this->chipOwnerSelection();

        return app(ReadWebhookCalls::class)->find('chip.webhook', 'chip.owner', $id, $ownerType, $ownerId, $includeGlobal);
    }

    protected function countChipWebhooks(): int
    {
        [$ownerType, $ownerId, $includeGlobal] = $this->chipOwnerSelection();

        return count(app(ReadWebhookCalls::class)->listByProvider(
            provider: 'chip.webhook',
            ownerConfigKey: 'chip.owner',
            ownerType: $ownerType,
            ownerId: $ownerId,
            includeGlobal: $includeGlobal,
            status: null,
            eventOrFailedOnly: true,
            since: null,
            orderBy: 'id',
            direction: 'asc',
            limit: PHP_INT_MAX,
        ));
    }

    /** @return list<WebhookCallRecord> */
    protected function listChipWebhooks(?string $status = null): array
    {
        [$ownerType, $ownerId, $includeGlobal] = $this->chipOwnerSelection();

        return app(ReadWebhookCalls::class)->listByProvider(
            provider: 'chip.webhook',
            ownerConfigKey: 'chip.owner',
            ownerType: $ownerType,
            ownerId: $ownerId,
            includeGlobal: $includeGlobal,
            status: $status,
            eventOrFailedOnly: true,
            since: null,
            orderBy: 'id',
            direction: 'asc',
            limit: PHP_INT_MAX,
        );
    }

    /** @return array{0: string|null, 1: string|null, 2: bool} */
    protected function chipOwnerSelection(): array
    {
        $scope = OwnerScopeConfigFactory::fromConfig('chip.owner');

        if (! $scope->enabled) {
            return [null, null, false];
        }

        $owner = OwnerContext::resolveConfigured($scope);

        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        return [$owner?->getMorphClass(), $owner === null ? null : (string) $owner->getKey(), $scope->includeGlobal];
    }
}

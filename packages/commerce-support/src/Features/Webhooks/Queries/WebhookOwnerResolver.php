<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Queries;

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookOwnerTuple;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookProviderRegistry;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use InvalidArgumentException;
use LogicException;

final readonly class WebhookOwnerResolver
{
    public function __construct(private WebhookProviderRegistry $providers) {}

    public function resolve(string $provider, ?WebhookOwnerTuple $requested): WebhookOwnerSelection
    {
        $this->assertCompleteTuple($requested);
        $scope = $this->scopeFor($provider);

        if (! $scope->enabled) {
            return $requested === null
                ? WebhookOwnerSelection::unfiltered()
                : new WebhookOwnerSelection(false, $requested->ownerType, $requested->ownerId, false);
        }

        [$ownerType, $ownerId, $includeGlobal] = $this->contextSelection($provider, $scope);

        if ($requested !== null && ($requested->ownerType !== $ownerType || $requested->ownerId !== $ownerId)) {
            throw new LogicException(sprintf('Webhook owner selection for provider "%s" does not match the current owner context.', $provider));
        }

        return new WebhookOwnerSelection(false, $ownerType, $ownerId, $includeGlobal);
    }

    public function resolveExactTuple(string $provider, WebhookOwnerTuple $requested): WebhookOwnerSelection
    {
        $this->assertCompleteTuple($requested);
        $scope = $this->scopeFor($provider);

        if ($scope->enabled) {
            $owner = OwnerContext::resolveConfigured($scope);

            if ($owner !== null
                && ($requested->ownerType !== $owner->getMorphClass() || $requested->ownerId !== (string) $owner->getKey())) {
                throw new LogicException(sprintf('Webhook owner selection for provider "%s" does not match the current owner context.', $provider));
            }
        }

        return new WebhookOwnerSelection(false, $requested->ownerType, $requested->ownerId, false);
    }

    public function resolveForBatchEnumeration(string $provider): WebhookOwnerSelection
    {
        $scope = $this->scopeFor($provider);

        if (! $scope->enabled) {
            return WebhookOwnerSelection::unfiltered();
        }

        $owner = OwnerContext::resolveConfigured($scope);

        if ($owner === null) {
            OwnerContext::assertResolvedOrExplicitGlobal(
                null,
                sprintf('Webhook provider "%s" requires an owner context or explicit global context to enumerate webhook owners.', $provider),
            );

            return WebhookOwnerSelection::unfiltered();
        }

        $includeGlobal = $scope->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal();

        return new WebhookOwnerSelection(false, $owner->getMorphClass(), (string) $owner->getKey(), $includeGlobal);
    }

    public function resolveForStore(string $provider, ?WebhookOwnerTuple $attributesTuple): ?WebhookOwnerTuple
    {
        $this->assertCompleteTuple($attributesTuple);

        if (! $this->providers->has($provider)) {
            return $attributesTuple;
        }

        $scope = $this->scopeFor($provider);

        if (! $scope->enabled) {
            return $attributesTuple;
        }

        [$ownerType, $ownerId] = $this->contextTuple($provider, $scope);

        if ($attributesTuple !== null) {
            if ($attributesTuple->ownerType !== $ownerType || $attributesTuple->ownerId !== $ownerId) {
                throw new LogicException(sprintf('Webhook owner attributes for provider "%s" do not match the current owner context.', $provider));
            }

            return $attributesTuple;
        }

        if ($ownerType === null || ! $scope->autoAssignOnCreate) {
            return null;
        }

        return new WebhookOwnerTuple($ownerType, $ownerId);
    }

    private function scopeFor(string $provider): OwnerScopeConfig
    {
        return OwnerScopeConfigFactory::fromConfig($this->providers->ownerConfigKeyFor($provider));
    }

    /**
     * @return array{0: string|null, 1: string|null, 2: bool}
     */
    private function contextSelection(string $provider, OwnerScopeConfig $scope): array
    {
        [$ownerType, $ownerId] = $this->contextTuple($provider, $scope);

        $includeGlobal = $ownerType !== null && $scope->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal();

        return [$ownerType, $ownerId, $includeGlobal];
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function contextTuple(string $provider, OwnerScopeConfig $scope): array
    {
        $owner = OwnerContext::resolveConfigured($scope);

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            sprintf('Webhook provider "%s" requires an owner context or explicit global context.', $provider),
        );

        return [$owner?->getMorphClass(), $owner === null ? null : (string) $owner->getKey()];
    }

    private function assertCompleteTuple(?WebhookOwnerTuple $tuple): void
    {
        if ($tuple !== null && ($tuple->ownerType === null) !== ($tuple->ownerId === null)) {
            throw new InvalidArgumentException('Webhook owner type and owner id must both be present or both be null.');
        }
    }
}

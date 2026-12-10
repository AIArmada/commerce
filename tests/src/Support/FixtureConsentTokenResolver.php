<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;

final class FixtureConsentTokenResolver implements ConsentTokenResolver
{
    /** @var array<string, string> */
    private array $tokens = [];

    public function resolve(string $propertyId, array $payload): ?string
    {
        if (is_string($payload['consent_token'] ?? null)) {
            return $payload['consent_token'];
        }

        $property = TrackedProperty::query()->withoutOwnerScope()->find($propertyId);
        if ($property === null) {
            return null;
        }

        return $this->grant($property);
    }

    public function grant(TrackedProperty $property): string
    {
        $id = (string) $property->id;
        $token = $this->tokens[$id] ?? null;

        if ($token !== null && SignalConsent::query()->withoutOwnerScope()->where('tracked_property_id', $id)
            ->where('token_hash', hash('sha256', $token))->exists()) {
            return $token;
        }

        $owner = OwnerContext::fromTypeAndId($property->owner_type, $property->owner_id);

        return $this->tokens[$id] = OwnerContext::withOwner($owner, fn (): string => app(ManageSignalConsent::class)
            ->grant($id, 'fixture-subject', ManageSignalConsent::PURPOSES, CarbonImmutable::now()->addDays(30)));
    }
}

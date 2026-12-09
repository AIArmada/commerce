<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final readonly class ReadSignalConsent implements ConsentRead
{
    public function __construct(private ConsentTokenResolver $tokens) {}

    public function allows(string $propertyId, string $purpose = 'analytics'): bool
    {
        $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->first();

        if ($property === null) {
            return false;
        }

        $consent = $this->query($property, [])->first();

        return $consent !== null && $consent->allows($purpose, CarbonImmutable::now());
    }

    /** @param array<string, mixed> $payload */
    public function lock(TrackedProperty $property, array $payload, string $purpose = 'analytics'): SignalConsent
    {
        $this->lockProperty($property);
        $consent = $this->query($property, $payload)->sharedLock()->first();

        if ($consent === null || ! $consent->allows($purpose, CarbonImmutable::now())) {
            throw new SignalConsentDenied;
        }

        return $consent;
    }

    public function lockById(TrackedProperty $property, string $consentId, string $purpose): SignalConsent
    {
        $this->lockProperty($property);
        $consent = SignalConsent::query()->withoutOwnerScope()
            ->where('tracked_property_id', $property->id)
            ->where('owner_type', $property->owner_type)
            ->where('owner_id', $property->owner_id)
            ->whereKey($consentId)->sharedLock()->first();

        if ($consent === null || ! $consent->allows($purpose, CarbonImmutable::now())) {
            throw new SignalConsentDenied;
        }

        return $consent;
    }

    private function lockProperty(TrackedProperty $property): void
    {
        $locked = TrackedProperty::query()->withoutOwnerScope()->whereKey($property->id)
            ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id)
            ->where('is_active', true)->sharedLock()->first();

        if ($locked === null) {
            throw new SignalConsentDenied;
        }
    }

    /** @param array<string, mixed> $payload
     * @return Builder<SignalConsent>
     */
    private function query(TrackedProperty $property, array $payload): Builder
    {
        $token = $this->tokens->resolve((string) $property->id, $payload);

        $query = SignalConsent::query()->withoutOwnerScope()
            ->where('tracked_property_id', $property->id)
            ->where('owner_type', $property->owner_type)
            ->where('owner_id', $property->owner_id);

        if ($token === null || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('token_hash', hash('sha256', $token));
    }
}

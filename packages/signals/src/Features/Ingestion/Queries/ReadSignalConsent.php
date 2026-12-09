<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\ConsentProof;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final readonly class ReadSignalConsent implements ConsentRead
{
    public function __construct(private ConsentTokenResolver $tokens) {}

    public function revision(string $propertyId): ?string
    {
        $consent = $this->current($propertyId);

        return $consent !== null && $consent->allows('analytics', CarbonImmutable::now()) && $consent->revision() !== null
            ? $consent->revision()
            : null;
    }

    public function allows(string $propertyId, string $purpose = 'analytics'): bool
    {
        $consent = $this->current($propertyId);

        return $consent !== null && $consent->allows($purpose, CarbonImmutable::now());
    }

    private function current(string $propertyId): ?SignalConsent
    {
        $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->where('is_active', true)->first();

        if ($property === null) {
            return null;
        }

        return $this->query($property, [])->first();
    }

    /** @param  array<string, mixed>  $payload */
    public function lock(TrackedProperty $property, array $payload, string $purpose = 'analytics', ?ConsentProof $proof = null): SignalConsent
    {
        return $this->lockEventContext($property, $payload, $purpose, $proof)['grant'];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{property: TrackedProperty, grant: SignalConsent}
     */
    public function lockEventContext(TrackedProperty $property, array $payload, string $purpose = 'analytics', ?ConsentProof $proof = null): array
    {
        $current = $this->lockProperty($property);

        if ($proof !== null) {
            $grant = $this->lockGrantById($current, $proof->consentId, $purpose);
            $revision = $grant->revision();

            if ($revision === null || ! hash_equals($revision, $proof->revision)) {
                throw new SignalConsentDenied;
            }

            return ['property' => $current, 'grant' => $grant];
        }

        $grant = $this->query($current, $payload)->sharedLock()->first();

        if ($grant === null || ! $grant->allows($purpose, CarbonImmutable::now())) {
            throw new SignalConsentDenied;
        }

        return ['property' => $current, 'grant' => $grant];
    }

    public function lockById(TrackedProperty $property, string $consentId, string $purpose): SignalConsent
    {
        return $this->lockGrantById($this->lockProperty($property), $consentId, $purpose);
    }

    private function lockGrantById(TrackedProperty $property, string $consentId, string $purpose): SignalConsent
    {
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

    private function lockProperty(TrackedProperty $property): TrackedProperty
    {
        $locked = TrackedProperty::query()->withoutOwnerScope()->whereKey($property->id)
            ->where('owner_type', $property->owner_type)->where('owner_id', $property->owner_id)
            ->where('is_active', true)->sharedLock()->first();

        if ($locked === null) {
            throw new SignalConsentDenied;
        }

        return $locked;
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

        $tokenHash = hash('sha256', $token);
        $revision = $payload['consent_revision'] ?? null;

        if ($revision !== null && (! is_string($revision) || ! hash_equals(hash('sha256', 'signals-browser-revision:' . $tokenHash), $revision))) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('token_hash', $tokenHash);
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\ConsentProof;
use AIArmada\Signals\Features\Ingestion\Support\LockedSignalContext;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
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
        $query = TrackedProperty::query()->whereKey($propertyId)->where('is_active', true);
        $property = SignalOwnershipGuard::ownerScopingEnabled()
            ? $query->forOwner()->first()
            : $query->withoutOwnerScope()->whereNull('owner_type')->whereNull('owner_id')->first();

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

    /**
     * Lock a property once and resolve each independently authorized batch member.
     * Only valid grants are returned; the surrounding acceptance transaction owns all locks.
     *
     * @param  array<int, array<string, mixed>>  $payloads
     * @return array{property: TrackedProperty, grants: array<int, SignalConsent>}
     */
    public function lockBatchEventContexts(TrackedProperty $property, array $payloads): array
    {
        $current = $this->lockProperty($property);
        $hashes = [];

        foreach ($payloads as $index => $payload) {
            $hash = $this->tokenHash($current, $payload);

            if ($hash !== null) {
                $hashes[$index] = $hash;
            }
        }

        $grants = [];

        if ($hashes !== []) {
            $rows = $this->propertyGrants($current)->whereIn('token_hash', array_values(array_unique($hashes)))
                ->orderBy('id')->sharedLock()->get()->keyBy('token_hash');

            foreach ($hashes as $index => $hash) {
                $grant = $rows->get($hash);

                if ($grant instanceof SignalConsent && $grant->allows('analytics', CarbonImmutable::now())) {
                    $grants[$index] = $grant;
                }
            }
        }

        return ['property' => $current, 'grants' => $grants];
    }

    /**
     * @param  array<string, ConsentProof>  $proofs
     * @return array{property: TrackedProperty, grants: array<string, SignalConsent>}
     */
    public function lockBatchProofContexts(TrackedProperty $property, array $proofs): array
    {
        $current = $this->lockProperty($property);
        $ids = array_values(array_unique(array_map(static fn (ConsentProof $proof): string => $proof->consentId, $proofs)));
        $rows = $this->propertyGrants($current)->whereIn('id', $ids)->orderBy('id')->sharedLock()->get()->keyBy('id');
        $grants = [];

        foreach ($proofs as $key => $proof) {
            $grant = $rows->get($proof->consentId);
            $revision = $grant?->revision();

            if ($grant instanceof SignalConsent && $grant->allows('analytics', CarbonImmutable::now()) && $revision !== null && hash_equals($revision, $proof->revision)) {
                $grants[$key] = $grant;
            }
        }

        return ['property' => $current, 'grants' => $grants];
    }

    /** @param array<string, mixed> $payload */
    public function grantFromContext(LockedSignalContext $context, TrackedProperty $property, array $payload, ?ConsentProof $proof): SignalConsent
    {
        $grant = $context->grantFor($property);

        if ($proof !== null) {
            $revision = $grant->revision();

            if ($grant->id !== $proof->consentId || $revision === null || ! hash_equals($revision, $proof->revision)) {
                throw new SignalConsentDenied;
            }
        } else {
            $hash = $this->tokenHash($property, $payload);

            if ($hash === null || $grant->token_hash === null || ! hash_equals($grant->token_hash, $hash)) {
                throw new SignalConsentDenied;
            }
        }

        return $grant;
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
        $hash = $this->tokenHash($property, $payload);
        $query = $this->propertyGrants($property);

        return $hash === null ? $query->whereRaw('1 = 0') : $query->where('token_hash', $hash);
    }

    /** @return Builder<SignalConsent> */
    private function propertyGrants(TrackedProperty $property): Builder
    {
        return SignalConsent::query()->withoutOwnerScope()
            ->where('tracked_property_id', $property->id)
            ->where('owner_type', $property->owner_type)
            ->where('owner_id', $property->owner_id);
    }

    /** @param array<string, mixed> $payload */
    private function tokenHash(TrackedProperty $property, array $payload): ?string
    {
        $token = $this->tokens->resolve((string) $property->id, $payload);

        if ($token === null || preg_match('/\\A[a-f0-9]{64}\\z/', $token) !== 1) {
            return null;
        }

        $tokenHash = hash('sha256', $token);
        $revision = $payload['consent_revision'] ?? null;

        if ($revision !== null && (! is_string($revision) || ! hash_equals(hash('sha256', 'signals-browser-revision:' . $tokenHash), $revision))) {
            return null;
        }

        return $tokenHash;
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use Carbon\CarbonImmutable;
use Closure;
use LogicException;
use PDO;

final class LockedSignalContext
{
    private bool $active = true;

    /** @var array<string, true> */
    private array $eventLocks = [];

    /** @var array<string, true> */
    private array $anonymousLocks = [];

    private function __construct(
        private readonly TrackedProperty $property,
        private readonly SignalConsent $grant,
        private readonly int $transactionLevel,
        private readonly PDO $pdo,
    ) {}

    /**
     * @template TResult
     *
     * @param  array<string, mixed>  $payload
     * @param  Closure(self): TResult  $callback
     * @return TResult
     */
    public static function run(ReadSignalConsent $reader, TrackedProperty $property, array $payload, ?ConsentProof $proof, Closure $callback): mixed
    {
        $level = $property->getConnection()->transactionLevel();

        if ($level === 0) {
            throw new LogicException('A locked Signals context requires a transaction.');
        }

        ['property' => $locked, 'grant' => $grant] = $reader->lockEventContext($property, $payload, proof: $proof);
        $context = new self($locked, $grant, $level, $property->getConnection()->getPdo());

        try {
            return $callback($context);
        } finally {
            $context->active = false;
        }
    }

    /**
     * @template TResult
     *
     * @param  array<string, ConsentProof>  $proofs
     * @param  Closure(array<string, self>): TResult  $callback
     * @return TResult
     */
    public static function runDeferredBatch(ReadSignalConsent $reader, TrackedProperty $property, array $proofs, Closure $callback): mixed
    {
        $connection = $property->getConnection();
        $level = $connection->transactionLevel();

        if ($level === 0) {
            throw new LogicException('A locked Signals context requires a transaction.');
        }

        if ($proofs === []) {
            return $callback([]);
        }

        try {
            ['property' => $locked, 'grants' => $grants] = $reader->lockBatchProofContexts($property, $proofs);
        } catch (SignalConsentDenied) {
            return $callback([]);
        }

        $contexts = [];

        foreach ($grants as $key => $grant) {
            $contexts[$key] = new self($locked, $grant, $level, $connection->getPdo());
        }

        try {
            return $callback($contexts);
        } finally {
            foreach ($contexts as $context) {
                $context->active = false;
            }
        }
    }

    private function __clone() {}

    public function property(): TrackedProperty
    {
        $this->assertActive($this->property);

        return clone $this->property;
    }

    public function grantFor(TrackedProperty $property): SignalConsent
    {
        $this->assertActive($property);

        if (! $this->grant->allows('analytics', CarbonImmutable::now())) {
            throw new SignalConsentDenied;
        }

        return clone $this->grant;
    }

    public function tryLockEvent(TrackedProperty $property, string $source, string $key): bool
    {
        $this->assertClaimLevel($property);

        if (! CrossTenantQuery::lockEventKey($property, $source, $key, wait: false)) {
            return false;
        }

        $this->eventLocks[json_encode([$source, $key], JSON_THROW_ON_ERROR)] = true;

        return true;
    }

    public function tryLockAnonymous(TrackedProperty $property, string $anonymousId): bool
    {
        $this->assertClaimLevel($property);

        if (! CrossTenantQuery::lockAnonymousIdentity($property, $this->grant->id, $anonymousId, wait: false)) {
            return false;
        }

        $this->anonymousLocks[$anonymousId] = true;

        return true;
    }

    public function lockEvent(TrackedProperty $property, string $source, string $key): void
    {
        $this->assertActive($property);

        if (! isset($this->eventLocks[json_encode([$source, $key], JSON_THROW_ON_ERROR)])) {
            CrossTenantQuery::lockEventKey($property, $source, $key);
        }
    }

    public function lockAnonymous(TrackedProperty $property, string $consentId, string $anonymousId): void
    {
        $this->assertActive($property);

        if ($consentId !== $this->grant->id) {
            throw new SignalConsentDenied;
        }

        if (! isset($this->anonymousLocks[$anonymousId])) {
            CrossTenantQuery::lockAnonymousIdentity($property, $consentId, $anonymousId);
        }
    }

    private function assertClaimLevel(TrackedProperty $property): void
    {
        $this->assertActive($property);

        if ($property->getConnection()->transactionLevel() !== $this->transactionLevel) {
            throw new LogicException('Deferred locks must be acquired before entering a nested recording transaction.');
        }
    }

    private function assertActive(TrackedProperty $property): void
    {
        if (! $this->active || $property->getConnection() !== $this->property->getConnection()
            || $property->getConnection()->getPdo() !== $this->pdo
            || ! $this->pdo->inTransaction()
            || $property->getConnection()->transactionLevel() < $this->transactionLevel
            || $property->id !== $this->property->id
            || $property->owner_type !== $this->property->owner_type
            || $property->owner_id !== $this->property->owner_id) {
            throw new SignalConsentDenied;
        }
    }
}

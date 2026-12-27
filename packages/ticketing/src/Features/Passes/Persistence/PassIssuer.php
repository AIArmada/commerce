<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Persistence;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Ticketing\Contracts\PassIssuerInterface;
use AIArmada\Ticketing\Data\PassIssuanceContext;
use AIArmada\Ticketing\Events\PassIssued;
use AIArmada\Ticketing\Exceptions\IssuanceQuantityExceededException;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Queries\MapPassData;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeIssuanceData;
use AIArmada\Ticketing\Support\TicketingOwnerGuard;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class PassIssuer implements PassIssuerInterface
{
    private const int MAX_COLLISION_ATTEMPTS = 10;

    private const int INSERT_CHUNK_SIZE = 200;

    public function __construct(
        private TicketTypeApi $ticketTypes,
        private MapPassData $mapPassData,
    ) {}

    public function issuePassesFor(PassIssuanceContext $context): array
    {
        if ($context->quantity <= 0) {
            return [];
        }

        $maxQuantity = (int) config('ticketing.issuance.max_quantity', 500);

        if ($context->quantity > $maxQuantity) {
            throw new IssuanceQuantityExceededException($maxQuantity, $context->quantity);
        }

        $scope = Pass::ownerScopeConfig();
        $owner = null;

        if ($scope->enabled) {
            $owner = OwnerContext::resolveConfigured($scope);
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
        }

        $issue = fn (): array => (new Pass)->getConnection()->transaction(
            fn (): array => $this->issueLocked($context, $owner),
        );

        return $scope->enabled ? OwnerContext::withOwner($owner, $issue) : $issue();
    }

    /** @return list<string> */
    private function issueLocked(PassIssuanceContext $context, ?Model $owner): array
    {
        $ticketType = $this->ticketTypes->lockIssuanceData($context->ticketTypeId);
        $passNumbers = $this->generatePassNumbers($context->quantity);
        $passes = new Collection;

        foreach ($passNumbers as $passNumber) {
            $passes->push($this->makePass($context, $ticketType, $passNumber, $owner));
        }

        $attempts = 0;

        while (true) {
            if (++$attempts > self::MAX_COLLISION_ATTEMPTS) {
                throw new RuntimeException('Unable to issue passes: unique code generation did not converge.');
            }

            try {
                return (new Pass)->getConnection()->transaction(function () use ($context, $passes): array {
                    $this->assertHomogeneousBatch($passes);

                    /** @var Pass $firstPass */
                    $firstPass = $passes->first();
                    TicketingOwnerGuard::assertRelations($firstPass, [
                        ['relation' => 'ticketType'],
                        ['relation' => 'ticketable', 'required' => true],
                        ['relation' => 'registration'],
                    ]);

                    $this->insertPasses($passes);

                    $ownerConfig = Pass::ownerScopeConfig();

                    foreach ($passes as $pass) {
                        $passData = $this->mapPassData->handle($pass);
                        $ownerType = $pass->getAttribute($ownerConfig->ownerTypeColumn);
                        $ownerId = $pass->getAttribute($ownerConfig->ownerIdColumn);
                        $pass->getConnection()->afterCommit(fn () => event(new PassIssued($passData, $context->issuedAt, $ownerType, $ownerId === null ? null : (string) $ownerId)));
                    }

                    return array_values(array_map(static fn (mixed $id): string => (string) $id, $passes->modelKeys()));
                });
            } catch (UniqueConstraintViolationException $exception) {
                if (! $this->replaceAllCollisions($passes)) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * All passes in a batch are built from one context, so they share the
     * ticket type, registration, and owner. Assert that here so guarding the
     * first pass covers the whole batch without per-row relation queries.
     *
     * @param  Collection<int, Pass>  $passes
     */
    private function assertHomogeneousBatch(Collection $passes): void
    {
        /** @var Pass|null $first */
        $first = $passes->first();

        if (! $first instanceof Pass) {
            return;
        }

        $ownerConfig = Pass::ownerScopeConfig();
        $keys = [
            'ticket_type_id',
            'ticketable_type',
            'ticketable_id',
            'registration_type',
            'registration_id',
            $ownerConfig->ownerTypeColumn,
            $ownerConfig->ownerIdColumn,
        ];

        foreach ($passes as $pass) {
            foreach ($keys as $key) {
                if ((string) $pass->getAttribute($key) !== (string) $first->getAttribute($key)) {
                    throw new RuntimeException('Pass issuance batch mixes ticket types, registrations, or owners.');
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function generatePassNumbers(int $quantity): array
    {
        $passNumbers = [];
        $attempts = 0;

        while (true) {
            if (++$attempts > self::MAX_COLLISION_ATTEMPTS) {
                throw new RuntimeException('Unable to generate unique pass numbers.');
            }

            for ($attempt = 0; count($passNumbers) < $quantity && $attempt < $quantity * self::MAX_COLLISION_ATTEMPTS; $attempt++) {
                $candidate = $this->generatePassNo();

                if (! in_array($candidate, $passNumbers, true)) {
                    $passNumbers[] = $candidate;
                }
            }

            if (count($passNumbers) < $quantity) {
                throw new RuntimeException('Unable to generate unique pass numbers.');
            }

            $collisions = $this->findCollisions('pass_no', $passNumbers);

            if ($collisions === []) {
                return $passNumbers;
            }

            $passNumbers = $this->replaceCollidingValues($passNumbers, $collisions, fn (): string => $this->generatePassNo());
        }
    }

    private function generatePassNo(): string
    {
        return (string) config('ticketing.defaults.pass_no_prefix', 'PASS-')
            . mb_strtoupper(Str::random(8));
    }

    private function makePass(
        PassIssuanceContext $context,
        TicketTypeIssuanceData $ticketType,
        string $passNumber,
        ?Model $owner,
    ): Pass {
        $pass = new Pass;
        $pass->setUniqueIds();
        $pass->ticketable_type = $ticketType->ticketableType;
        $pass->ticketable_id = $ticketType->ticketableId;
        $pass->ticket_type_id = $ticketType->id;
        $pass->registration_type = $context->registrationType;
        $pass->registration_id = $context->registrationId;
        $pass->occurrence_id = $context->occurrenceId;
        $pass->session_id = $context->sessionId;
        $pass->pass_no = $passNumber;
        $pass->qr_code = (string) Str::uuid();
        $pass->barcode = Str::random(16);
        $pass->status = 'issued';
        $pass->issued_at = $context->issuedAt;
        $pass->metadata = $context->metadata;
        $pass->created_at = Carbon::instance($context->issuedAt);
        $pass->updated_at = Carbon::instance($context->issuedAt);

        if ($owner !== null) {
            $pass->assignOwner($owner);
        }

        $pass->transfer_expires_at = $ticketType->transferWindowEndsAt;

        return $pass;
    }

    /**
     * Bulk insert intentionally bypasses model events (creating/created
     * observers, casts on write). Owner scoping is enforced up front by
     * asserting a homogeneous batch and guarding the first pass, and
     * issuance is observable via the per-pass PassIssued events.
     *
     * @param  Collection<int, Pass>  $passes
     */
    private function insertPasses(Collection $passes): void
    {
        $attempts = 0;

        while (true) {
            if (++$attempts > self::MAX_COLLISION_ATTEMPTS) {
                throw new RuntimeException('Unable to issue passes: unique code generation did not converge.');
            }

            if ($this->replaceAllCollisions($passes)) {
                continue;
            }

            foreach ($passes->chunk(self::INSERT_CHUNK_SIZE) as $chunk) {
                Pass::query()->insert($chunk->map(
                    fn (Pass $pass): array => $pass->getAttributes(),
                )->all());
            }

            foreach ($passes as $pass) {
                $pass->exists = true;
                $pass->wasRecentlyCreated = true;
                $pass->syncOriginal();
            }

            return;
        }
    }

    /**
     * Regenerate colliding unique codes across the batch. Returns whether
     * any collision was found (and repaired).
     *
     * @param  Collection<int, Pass>  $passes
     */
    private function replaceAllCollisions(Collection $passes): bool
    {
        $repaired = false;
        $generators = [
            'pass_no' => fn (): string => $this->generatePassNo(),
            'qr_code' => fn (): string => (string) Str::uuid(),
            'barcode' => fn (): string => Str::random(16),
        ];

        foreach ($generators as $column => $generate) {
            $values = $passes->map(fn (Pass $pass): ?string => $pass->getAttribute($column))->filter()->values()->all();
            $collisions = array_values(array_unique([...$this->findCollisions($column, array_values($values)), ...array_keys(array_filter(array_count_values($values), static fn (int $count): bool => $count > 1))]));

            if ($collisions === []) {
                continue;
            }

            $repaired = true;
            $reserved = array_fill_keys($values, true);

            foreach ($passes as $pass) {
                $current = $pass->getAttribute($column);

                if (! in_array($current, $collisions, true)) {
                    continue;
                }

                $candidate = $this->uniqueCandidate($generate, $reserved);

                $reserved[$candidate] = true;
                $pass->setAttribute($column, $candidate);
            }
        }

        return $repaired;
    }

    /** @param array<string, bool> $reserved */
    private function uniqueCandidate(callable $generate, array $reserved): string
    {
        for ($attempt = 0; $attempt < self::MAX_COLLISION_ATTEMPTS; $attempt++) {
            $candidate = $generate();

            if (! isset($reserved[$candidate])) {
                return $candidate;
            }
        }

        throw new RuntimeException('Unable to generate unique pass codes.');
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function findCollisions(string $column, array $values): array
    {
        if ($values === []) {
            return [];
        }

        return array_values(Pass::query()
            ->withoutOwnerScope()
            ->whereIn($column, $values)
            ->pluck($column)
            ->map(static fn (mixed $value): string => (string) $value)
            ->all());
    }

    /**
     * @param  list<string>  $values
     * @param  list<string>  $collisions
     * @return list<string>
     */
    private function replaceCollidingValues(array $values, array $collisions, callable $generate): array
    {
        $reserved = array_fill_keys($values, true);

        foreach ($values as $index => $value) {
            if (! in_array($value, $collisions, true)) {
                continue;
            }

            $candidate = $this->uniqueCandidate($generate, $reserved);

            $reserved[$candidate] = true;
            $values[$index] = $candidate;
        }

        return $values;
    }
}

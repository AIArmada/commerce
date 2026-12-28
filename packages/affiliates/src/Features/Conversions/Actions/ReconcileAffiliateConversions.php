<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaims;
use AIArmada\Affiliates\Features\Conversions\Api\AuthoritativeConversionSource;
use AIArmada\Affiliates\Features\Conversions\Api\BudgetCommitmentGuard;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionMaturity;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReconciliation;
use AIArmada\Affiliates\Features\Conversions\Api\VerifiedServicePosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateReconciliationDiscrepancy;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\QualifiedConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LogicException;
use Throwable;

final readonly class ReconcileAffiliateConversions implements ConversionReconciliation
{
    private const array EFFECTIVE_ADJUSTMENT_STATUSES = ['pending', 'qualified', 'approved', 'paid'];

    public function __construct(
        private AuthoritativeConversionSource $source,
        private ApplyConversionAccounting $accounting,
        private ConversionMaturity $maturity,
    ) {}

    public function run(): int
    {
        $created = 0;

        foreach ($this->source->expectedSales() as $row) {
            $normalized = $this->normalizeRow($row);
            $owner = OwnerContext::fromTypeAndId($normalized['owner_type'], $normalized['owner_id']);

            $created += OwnerContext::withOwner($owner, function () use ($normalized): int {
                return $this->reconcileRow($normalized);
            });
        }

        $created += (int) (new OwnerBatchRunner([AffiliateConversion::class]))
            ->run(fn (): int => $this->reconcileOverdue());

        return $created;
    }

    /**
     * @return array<string, mixed>
     */
    public function resolve(string $discrepancyId, ?string $evidenceClaimId = null): array
    {
        $connection = (new AffiliateReconciliationDiscrepancy)->getConnection();

        return $connection->transaction(function () use ($discrepancyId, $evidenceClaimId): array {
            $discrepancy = AffiliateReconciliationDiscrepancy::query()
                ->forOwner()
                ->whereKey($discrepancyId)
                ->lockForUpdate()
                ->firstOrFail();

            $owner = OwnerContext::fromTypeAndId($discrepancy->owner_type, $discrepancy->owner_id);

            return OwnerContext::withOwner($owner, function () use ($discrepancy, $evidenceClaimId): array {
                if ($discrepancy->status === 'resolved') {
                    return is_array($discrepancy->resolution) ? $discrepancy->resolution : ['already_resolved' => true];
                }

                $fresh = $discrepancy->kind === 'overdue_processing'
                    ? ($discrepancy->expected ?? [])
                    : $this->freshExpected($discrepancy);

                if ($fresh === null) {
                    return ['action' => 'unresolved', 'reason' => 'authoritative evidence no longer reported'];
                }

                if ($evidenceClaimId !== null && ! $this->claimIsAdmissible($fresh, $evidenceClaimId)) {
                    return ['action' => 'unresolved', 'reason' => 'evidence claim is not admissible for this discrepancy'];
                }

                $resolution = match ($discrepancy->kind) {
                    'missing_conversion' => $this->recoverMissingConversion($discrepancy, $fresh),
                    'incorrect_amount' => $this->recoverIncorrectAmount($discrepancy, $fresh),
                    'missing_refund_reversal' => $this->recoverMissingRefund($discrepancy, $fresh),
                    'overdue_processing' => $this->recoverOverdue($discrepancy),
                    'duplicate_conversion' => throw new LogicException('Duplicate conversions require manual review; no automatic recovery is safe.'),
                    default => throw new LogicException("Unknown discrepancy kind [{$discrepancy->kind}]."),
                };

                if (($resolution['action'] ?? null) === 'unresolved') {
                    return $resolution;
                }

                $discrepancy->forceFill([
                    'status' => 'resolved',
                    'resolved_at' => CarbonImmutable::now(),
                    'evidence_claim_id' => $evidenceClaimId ?? $discrepancy->evidence_claim_id,
                    'resolution' => $resolution,
                ])->save();

                return $resolution;
            });
        }, attempts: 3);
    }

    /** @param array<string, mixed> $expected */
    private function claimIsAdmissible(array $expected, string $claimId): bool
    {
        $claimant = $expected['claimant_reference'] ?? null;
        $scope = $expected['scope_reference'] ?? null;
        $externalReference = $expected['external_reference'] ?? null;
        $eventType = $expected['event_type'] ?? 'purchase';
        $currency = $expected['currency'] ?? null;
        $verifiedMinor = $expected['value_minor'] ?? null;

        if (! is_string($claimant) || $claimant === ''
            || ! is_string($scope) || $scope === ''
            || ! is_string($externalReference) || $externalReference === ''
            || ! is_string($eventType) || $eventType === ''
            || ! is_string($currency) || $currency === ''
            || ! is_int($verifiedMinor) || $verifiedMinor < 0) {
            return false;
        }

        return app(ConversionEvidenceClaims::class)->admissibleEvidence(
            $claimId,
            $externalReference,
            $eventType,
            $currency,
            $verifiedMinor,
            $claimant,
            $scope,
        ) !== null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalizeRow(array $row): array
    {
        foreach (['external_reference', 'affiliate_id', 'currency'] as $required) {
            if (! is_string($row[$required] ?? null) || mb_trim($row[$required]) === '') {
                throw new InvalidArgumentException("Authoritative conversion evidence requires [{$required}].");
            }
        }

        foreach (['value_minor', 'commission_minor'] as $required) {
            if (! is_numeric($row[$required] ?? null)) {
                throw new InvalidArgumentException("Authoritative conversion evidence requires numeric [{$required}].");
            }
        }

        $ownerType = is_string($row['owner_type'] ?? null) && mb_trim($row['owner_type']) !== ''
            ? mb_trim($row['owner_type'])
            : null;
        $ownerId = null;

        if (($row['owner_id'] ?? null) !== null) {
            if (! is_string($row['owner_id']) && ! is_int($row['owner_id'])) {
                throw new InvalidArgumentException('Authoritative conversion owner identity is invalid.');
            }

            $ownerId = mb_trim((string) $row['owner_id']);

            if ($ownerId === '') {
                throw new InvalidArgumentException('Authoritative conversion owner identity is invalid.');
            }
        }

        if (($ownerType === null) !== ($ownerId === null)) {
            throw new InvalidArgumentException('Authoritative conversion owner tuple is incomplete.');
        }

        $occurredAt = null;

        if (array_key_exists('occurred_at', $row) && $row['occurred_at'] !== null && $row['occurred_at'] !== '') {
            if ($row['occurred_at'] instanceof DateTimeInterface) {
                $occurredAt = CarbonImmutable::instance($row['occurred_at'])->utc()->toIso8601String();
            } elseif (is_string($row['occurred_at'])) {
                $occurredAt = CarbonImmutable::parse(mb_trim($row['occurred_at']))->utc()->toIso8601String();
            } else {
                throw new InvalidArgumentException('Authoritative conversion occurred_at is invalid.');
            }
        }

        $optional = fn (string $key): ?string => is_string($row[$key] ?? null) && mb_trim($row[$key]) !== ''
            ? mb_trim($row[$key])
            : null;

        return [
            'external_reference' => mb_trim($row['external_reference']),
            'affiliate_id' => mb_trim($row['affiliate_id']),
            'value_minor' => (int) $row['value_minor'],
            'commission_minor' => (int) $row['commission_minor'],
            'currency' => mb_strtoupper(mb_trim($row['currency'])),
            'refunded_value_minor' => isset($row['refunded_value_minor']) && is_numeric($row['refunded_value_minor']) ? (int) $row['refunded_value_minor'] : null,
            'refunded_commission_minor' => isset($row['refunded_commission_minor']) && is_numeric($row['refunded_commission_minor']) ? (int) $row['refunded_commission_minor'] : null,
            'occurred_at' => $occurredAt,
            'program_id' => $optional('program_id'),
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'event_type' => $optional('event_type'),
            'conversion_type' => $optional('conversion_type'),
            'channel' => $optional('channel'),
            'origin' => $optional('origin'),
            'source_scope' => $optional('source_scope'),
            'source_ref' => $optional('source_ref'),
            'accepted_external_leg_id' => $optional('accepted_external_leg_id'),
            'scope_reference' => $optional('scope_reference'),
            'claimant_reference' => $optional('claimant_reference'),
        ];
    }

    /** @param array<string, mixed> $expected */
    private function reconcileRow(array $expected): int
    {
        $conversionType = is_string($expected['conversion_type'] ?? null) ? $expected['conversion_type'] : 'purchase';
        $query = $this->ownerScopedConversions($expected['owner_type'], $expected['owner_id'])
            ->where('external_reference', $expected['external_reference'])
            ->where('affiliate_id', $expected['affiliate_id'])
            ->where('conversion_type', $conversionType)
            ->orderBy('id');

        $purchases = $query->get();
        $active = $purchases->filter(fn (AffiliateConversion $conversion): bool => ! $conversion->status->equals(RejectedConversion::class));

        if ($active->count() > 1) {
            $ids = $active->map(static fn (AffiliateConversion $conversion): string => (string) $conversion->getKey())->sort()->values()->all();

            return (int) $this->recordDiscrepancy('duplicate_conversion', $expected, [
                'conversion_ids' => $ids,
                'count' => count($ids),
            ], $active->first());
        }

        $conversion = $active->first();

        if ($conversion === null) {
            return (int) $this->recordDiscrepancy('missing_conversion', $expected, null, null);
        }

        $adjustments = $this->effectiveAdjustments($conversion);
        $adjustmentCommission = (int) $adjustments->sum('commission_minor');
        $adjustmentValue = (int) $adjustments->sum('value_minor');
        $netCommission = (int) $conversion->commission_minor + $adjustmentCommission;
        $netValue = (int) $conversion->value_minor + $adjustmentValue;
        $isReversed = $conversion->status->equals(ReversedConversion::class);

        if (mb_strtoupper((string) $conversion->commission_currency) !== $expected['currency']) {
            return (int) $this->recordDiscrepancy('incorrect_amount', $expected, [
                'currency' => (string) $conversion->commission_currency,
                'expected_currency' => $expected['currency'],
                'conversion_id' => (string) $conversion->getKey(),
            ], $conversion);
        }

        if ($expected['program_id'] !== null
            && (string) $conversion->affiliate_program_id !== (string) $expected['program_id']) {
            return (int) $this->recordDiscrepancy('incorrect_amount', $expected, [
                'program_id' => $conversion->affiliate_program_id,
                'expected_program_id' => $expected['program_id'],
                'conversion_id' => (string) $conversion->getKey(),
            ], $conversion);
        }

        foreach (['source_scope', 'source_ref', 'accepted_external_leg_id', 'event_type'] as $field) {
            if ($expected[$field] !== null && (string) $conversion->getAttribute($field) !== (string) $expected[$field]) {
                return (int) $this->recordDiscrepancy('incorrect_amount', $expected, [
                    $field => $conversion->getAttribute($field),
                    'expected_' . $field => $expected[$field],
                    'conversion_id' => (string) $conversion->getKey(),
                ], $conversion);
            }
        }

        $qualifiedCommission = $this->qualifiedRefundMinor($conversion, 'commission_minor');
        $qualifiedValue = $this->qualifiedRefundMinor($conversion, 'value_minor');
        $expectedRefundCommission = max(0, (int) ($expected['refunded_commission_minor'] ?? 0));
        $expectedRefundValue = max(0, (int) ($expected['refunded_value_minor'] ?? 0));

        if (! $isReversed
            && (($expectedRefundCommission > 0 && $qualifiedCommission < $expectedRefundCommission)
                || ($expectedRefundValue > 0 && $qualifiedValue < $expectedRefundValue))) {
            return (int) $this->recordDiscrepancy('missing_refund_reversal', $expected, [
                'reversed_commission_minor' => $qualifiedCommission,
                'reversed_value_minor' => $qualifiedValue,
                'expected_refunded_commission_minor' => $expectedRefundCommission,
                'expected_refunded_value_minor' => $expectedRefundValue,
                'conversion_id' => (string) $conversion->getKey(),
            ], $conversion);
        }

        $expectedNetValue = $isReversed
            ? $expected['value_minor']
            : $expected['value_minor'] - $expectedRefundValue;

        if ($netValue !== $expectedNetValue) {
            return (int) $this->recordDiscrepancy('incorrect_amount', $expected, [
                'net_value_minor' => $netValue,
                'expected_value_minor' => $expectedNetValue,
                'conversion_id' => (string) $conversion->getKey(),
            ], $conversion);
        }

        $expectedNetCommission = $expected['commission_minor'] - $expectedRefundCommission;

        if (! $isReversed && $netCommission !== $expectedNetCommission) {
            return (int) $this->recordDiscrepancy('incorrect_amount', $expected, [
                'net_commission_minor' => $netCommission,
                'expected_commission_minor' => $expectedNetCommission,
                'conversion_id' => (string) $conversion->getKey(),
            ], $conversion);
        }

        return 0;
    }

    private function reconcileOverdue(): int
    {
        $created = 0;
        $now = CarbonImmutable::now();

        $overdue = AffiliateConversion::query()
            ->forOwner(includeGlobal: false)
            ->where('status', QualifiedConversion::value())
            ->whereNull('parent_conversion_id')
            ->whereNotNull('mature_at')
            ->where('mature_at', '<=', $now)
            ->select([
                'id',
                'external_reference',
                'affiliate_id',
                'value_minor',
                'commission_minor',
                'commission_currency',
                'occurred_at',
                'affiliate_program_id',
                'owner_type',
                'owner_id',
                'event_type',
                'conversion_type',
                'channel',
                'origin',
                'source_scope',
                'source_ref',
                'accepted_external_leg_id',
                'mature_at',
            ]);

        foreach ($overdue->lazyById(200, 'id')->chunk(200) as $chunk) {
            $byOwner = $chunk->groupBy(static fn (AffiliateConversion $conversion): string => ($conversion->owner_type ?? 'global') . '|' . (string) ($conversion->owner_id ?? 'global'));

            foreach ($byOwner as $ownerGroup) {
                $first = $ownerGroup->first();

                if (! $first instanceof AffiliateConversion) {
                    continue;
                }

                $owner = OwnerContext::fromTypeAndId($first->owner_type, $first->owner_id);

                $created += OwnerContext::withOwner($owner, function () use ($ownerGroup): int {
                    $candidates = [];

                    foreach ($ownerGroup as $conversion) {
                        $expected = [
                            'external_reference' => $conversion->external_reference,
                            'affiliate_id' => (string) $conversion->affiliate_id,
                            'value_minor' => (int) $conversion->value_minor,
                            'commission_minor' => (int) $conversion->commission_minor,
                            'currency' => (string) $conversion->commission_currency,
                            'refunded_value_minor' => null,
                            'refunded_commission_minor' => null,
                            'occurred_at' => $conversion->occurred_at?->utc()->toIso8601String(),
                            'program_id' => $conversion->affiliate_program_id,
                            'owner_type' => $conversion->owner_type,
                            'owner_id' => $conversion->owner_id === null ? null : (string) $conversion->owner_id,
                            'event_type' => $conversion->event_type,
                            'conversion_type' => $conversion->conversion_type,
                            'channel' => $conversion->channel,
                            'origin' => $conversion->origin,
                            'source_scope' => $conversion->source_scope,
                            'source_ref' => $conversion->source_ref,
                            'accepted_external_leg_id' => $conversion->accepted_external_leg_id,
                            'scope_reference' => null,
                            'claimant_reference' => null,
                        ];
                        $actual = [
                            'mature_at' => $conversion->mature_at?->toIso8601String(),
                            'conversion_id' => (string) $conversion->getKey(),
                        ];
                        $hash = $this->discrepancyEvidenceHash('overdue_processing', $expected, $actual, $conversion);
                        $candidates[] = ['expected' => $expected, 'actual' => $actual, 'conversion' => $conversion, 'hash' => $hash];
                    }

                    $hashes = array_values(array_unique(array_column($candidates, 'hash')));
                    $existing = AffiliateReconciliationDiscrepancy::query()
                        ->withoutOwnerScope()
                        ->whereIn('evidence_hash', $hashes)
                        ->selectRaw("evidence_hash, COUNT(*) AS total_count, SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_count")
                        ->groupBy('evidence_hash')
                        ->get()
                        ->keyBy('evidence_hash');
                    $made = 0;

                    foreach ($candidates as $candidate) {
                        $state = $existing->get($candidate['hash']);

                        if ((int) ($state->open_count ?? 0) > 0) {
                            continue;
                        }

                        $sequence = (int) ($state->total_count ?? 0) + 1;

                        if ($this->recordDiscrepancy(
                            'overdue_processing',
                            $candidate['expected'],
                            $candidate['actual'],
                            $candidate['conversion'],
                            $candidate['hash'],
                            $sequence,
                            true,
                        )) {
                            $made++;
                        }
                    }

                    return $made;
                });
            }
        }

        return $created;
    }

    /**
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>|null  $actual
     */
    private function discrepancyEvidenceHash(string $kind, array $expected, ?array $actual, ?AffiliateConversion $conversion): string
    {
        $ownerType = $conversion !== null ? $conversion->owner_type : ($expected['owner_type'] ?? null);
        $ownerId = $conversion !== null && $conversion->owner_id !== null
            ? (string) $conversion->owner_id
            : ($expected['owner_id'] ?? null);

        if ($conversion !== null && $conversion->owner_id === null && ($expected['owner_id'] ?? null) !== null) {
            $ownerId = $expected['owner_id'];
        }

        return hash('sha256', $this->canonicalJson([
            'kind' => $kind,
            'owner_type' => $ownerType ?? 'global',
            'owner_id' => $ownerId ?? 'global',
            'conversion_id' => $conversion === null ? null : (string) $conversion->getKey(),
            'expected' => $expected,
            'actual' => $actual,
        ]));
    }

    /**
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>|null  $actual
     */
    private function recordDiscrepancy(string $kind, array $expected, ?array $actual, ?AffiliateConversion $conversion, ?string $evidenceHash = null, ?int $sequence = null, bool $skipOpenLookup = false): bool
    {
        $ownerType = $conversion !== null ? $conversion->owner_type : ($expected['owner_type'] ?? null);
        $ownerId = $conversion !== null && $conversion->owner_id !== null
            ? (string) $conversion->owner_id
            : ($expected['owner_id'] ?? null);

        if ($conversion !== null && $conversion->owner_id === null && ($expected['owner_id'] ?? null) !== null) {
            $ownerId = $expected['owner_id'];
        }

        $evidenceHash ??= $this->discrepancyEvidenceHash($kind, $expected, $actual, $conversion);

        if ($skipOpenLookup) {
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $currentSequence = ($sequence ?? 1) + $attempt;
                if ($this->persistDiscrepancy($kind, $expected, $actual, $conversion, $evidenceHash, $ownerType, $ownerId, $currentSequence)) {
                    return true;
                }
            }

            return false;
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $existingOpen = AffiliateReconciliationDiscrepancy::query()
                ->withoutOwnerScope()
                ->where('evidence_hash', $evidenceHash)
                ->where('status', 'open')
                ->first();

            if ($existingOpen !== null) {
                return false;
            }

            $currentSequence = AffiliateReconciliationDiscrepancy::query()
                ->withoutOwnerScope()
                ->where('evidence_hash', $evidenceHash)
                ->count() + 1;

            if ($this->persistDiscrepancy($kind, $expected, $actual, $conversion, $evidenceHash, $ownerType, $ownerId, $currentSequence)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>|null  $actual
     */
    private function persistDiscrepancy(string $kind, array $expected, ?array $actual, ?AffiliateConversion $conversion, string $evidenceHash, ?string $ownerType, string | int | null $ownerId, int $sequence): bool
    {
        $idempotencyKey = hash('sha256', implode('|', ['reconciliation-discrepancy', $evidenceHash, (string) $sequence]));

        $discrepancy = new AffiliateReconciliationDiscrepancy;
        $discrepancy->forceFill([
            'kind' => $kind,
            'status' => 'open',
            'conversion_id' => $conversion === null ? null : (string) $conversion->getKey(),
            'affiliate_id' => isset($expected['affiliate_id']) && is_string($expected['affiliate_id']) ? $expected['affiliate_id'] : ($conversion?->affiliate_id),
            'external_reference' => isset($expected['external_reference']) && is_string($expected['external_reference']) ? $expected['external_reference'] : null,
            'idempotency_key' => $idempotencyKey,
            'evidence_hash' => $evidenceHash,
            'expected' => $expected,
            'actual' => $actual,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
        ]);

        try {
            $discrepancy->getConnection()->transaction(function () use ($discrepancy): void {
                if (! $discrepancy->save()) {
                    throw new LogicException('Reconciliation discrepancy creation was cancelled.');
                }
            }, attempts: 1);

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /** @return array<string, mixed>|null */
    private function freshExpected(AffiliateReconciliationDiscrepancy $discrepancy): ?array
    {
        $stored = is_array($discrepancy->expected) ? $discrepancy->expected : [];
        $identity = $this->expectedIdentity($stored);
        $reference = $identity['external_reference'];
        $matches = [];
        $rows = null;

        if ($reference !== null && method_exists($this->source, 'expectedSalesForReferences')) {
            $loader = Closure::fromCallable([$this->source, 'expectedSalesForReferences']);
            $loaded = $loader([$reference]);

            if (is_iterable($loaded)) {
                $rows = $loaded;
            }
        }

        foreach ($rows ?? $this->source->expectedSales() as $row) {
            $normalized = $this->normalizeRow($row);

            if ($this->expectedIdentity($normalized) === $identity) {
                $matches[] = $normalized;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function expectedIdentity(array $row): array
    {
        $value = static fn (string $key): ?string => is_string($row[$key] ?? null) && mb_trim($row[$key]) !== ''
            ? mb_trim($row[$key])
            : null;
        $ownerId = $row['owner_id'] ?? null;

        return [
            'external_reference' => $value('external_reference'),
            'affiliate_id' => $value('affiliate_id'),
            'owner_type' => $value('owner_type'),
            'owner_id' => $ownerId === null ? null : (string) $ownerId,
            'program_id' => $value('program_id'),
            'event_type' => $value('event_type'),
            'conversion_type' => $value('conversion_type'),
            'source_scope' => $value('source_scope'),
            'source_ref' => $value('source_ref'),
            'accepted_external_leg_id' => $value('accepted_external_leg_id'),
            'scope_reference' => $value('scope_reference'),
            'claimant_reference' => $value('claimant_reference'),
        ];
    }

    /**
     * @param  array<string, mixed>  $expected
     * @return array<string, mixed>
     */
    private function recoverMissingConversion(AffiliateReconciliationDiscrepancy $discrepancy, array $expected): array
    {
        $affiliateId = $expected['affiliate_id'] ?? null;
        $programId = $expected['program_id'] ?? null;
        $occurredAtRaw = $expected['occurred_at'] ?? null;
        $currency = $expected['currency'] ?? null;
        $valueMinor = $expected['value_minor'] ?? null;
        $commissionMinor = $expected['commission_minor'] ?? null;
        $conversionType = is_string($expected['conversion_type'] ?? null) ? $expected['conversion_type'] : 'purchase';
        $eventType = is_string($expected['event_type'] ?? null) && $expected['event_type'] !== '' ? $expected['event_type'] : 'purchase';

        if (! is_string($affiliateId) || $affiliateId === ''
            || ! is_string($currency) || $currency === ''
            || ! is_int($valueMinor) || $valueMinor < 0
            || ! is_int($commissionMinor) || $commissionMinor < 0) {
            return ['action' => 'unresolved', 'reason' => 'authoritative conversion identity or commission terms are incomplete'];
        }

        if (($expected['source_scope'] ?? null) !== null || ($expected['accepted_external_leg_id'] ?? null) !== null || ($expected['origin'] ?? null) === VerifiedServicePosting::SOURCE) {
            return ['action' => 'unresolved', 'reason' => 'canonical recorder cannot attest external source scope or accepted leg identity'];
        }

        $occurredAt = null;

        if (is_string($occurredAtRaw) && $occurredAtRaw !== '') {
            try {
                $occurredAt = CarbonImmutable::parse($occurredAtRaw)->utc();
            } catch (Throwable) {
                return ['action' => 'unresolved', 'reason' => 'authoritative occurrence time is invalid'];
            }

            if ($occurredAt->greaterThan(CarbonImmutable::now())) {
                return ['action' => 'unresolved', 'reason' => 'authoritative occurrence time is in the future'];
            }
        }

        $existingRows = $this->ownerScopedConversions($expected['owner_type'], $expected['owner_id'])
            ->where('external_reference', $discrepancy->external_reference)
            ->where('affiliate_id', $affiliateId)
            ->where('conversion_type', $conversionType)
            ->orderBy('id')
            ->get();
        $nonRejected = $existingRows->filter(fn (AffiliateConversion $conversion): bool => ! $conversion->status->equals(RejectedConversion::class));

        if ($nonRejected->count() > 1) {
            return ['action' => 'unresolved', 'reason' => 'authoritative event matches multiple existing conversions'];
        }

        $existing = $nonRejected->first();

        if ($existing instanceof AffiliateConversion) {
            if ($existing->status->equals(ReversedConversion::class)) {
                return ['action' => 'unresolved', 'reason' => 'authoritative event is bound to a reversed conversion'];
            }

            if (! $this->matchesAvailableExpectedTerms($existing, $expected, $conversionType, $currency, $valueMinor, $commissionMinor, $occurredAt, $programId)) {
                return ['action' => 'unresolved', 'reason' => 'existing conversion conflicts with authoritative identity or terms'];
            }

            return ['action' => 'already_exists', 'conversion_id' => (string) $existing->getKey()];
        }

        if ($existingRows->contains(fn (AffiliateConversion $conversion): bool => $conversion->status->equals(RejectedConversion::class))) {
            return ['action' => 'unresolved', 'reason' => 'authoritative event is bound to a rejected conversion'];
        }

        if (! is_string($programId) || $programId === '' || $occurredAt === null) {
            return ['action' => 'unresolved', 'reason' => 'authoritative conversion identity or commission terms are incomplete'];
        }

        $connection = (new AffiliateConversion)->getConnection();
        $connectionId = spl_object_id($connection);

        if (app(AffiliateProfileReader::class)->find($affiliateId, $connectionId, includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled ? false : true) === null) {
            return ['action' => 'unresolved', 'reason' => 'authoritative affiliate is unknown'];
        }

        if (! app(ProgramReferenceReader::class)->existsForOwner($programId, $expected['owner_type'], $expected['owner_id'], $connectionId, false)) {
            return ['action' => 'unresolved', 'reason' => 'authoritative program is unknown'];
        }

        try {
            $createdId = $connection->transaction(function () use ($discrepancy, $expected, $affiliateId, $programId, $occurredAt, $currency, $valueMinor, $conversionType, $eventType, $commissionMinor): string {
                $payload = [
                    'affiliate_id' => $affiliateId,
                    'affiliate_program_id' => $programId,
                    'external_reference' => $discrepancy->external_reference,
                    'conversion_type' => $conversionType,
                    'event_type' => $eventType,
                    'subtotal' => $valueMinor,
                    'total' => $valueMinor,
                    'commission_currency' => $currency,
                    'occurred_at' => $occurredAt,
                    'metadata' => [
                        'reconciliation_discrepancy_id' => (string) $discrepancy->getKey(),
                        'recovered_from_evidence' => $expected,
                    ],
                ];

                foreach (['channel', 'origin', 'source_ref'] as $key) {
                    if (($expected[$key] ?? null) !== null) {
                        $payload[$key] = $expected[$key];
                    }
                }

                $recorded = app(RecordAffiliateConversion::class)->recordForOrderPayload($payload);

                if ($recorded === null) {
                    throw new LogicException('canonical recorder declined the recovery');
                }

                $model = AffiliateConversion::query()
                    ->withoutOwnerScope()
                    ->whereKey($recorded->id)
                    ->first();

                if (! $model instanceof AffiliateConversion
                    || $model->status->equals(RejectedConversion::class)
                    || $model->status->equals(ReversedConversion::class)
                    || ! $this->matchesExpectedConversion($model, $expected, $programId, $conversionType, $eventType, $occurredAt, $currency, $valueMinor, $commissionMinor)) {
                    throw new LogicException('canonical pricing or identity does not match authoritative evidence');
                }

                return (string) $model->getKey();
            }, attempts: 1);
        } catch (InvalidArgumentException | LogicException | ModelNotFoundException $exception) {
            return ['action' => 'unresolved', 'reason' => 'canonical recovery rejected evidence: ' . $exception->getMessage()];
        }

        return ['action' => 'created_conversion', 'conversion_id' => $createdId];
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    private function matchesAvailableExpectedTerms(
        AffiliateConversion $conversion,
        array $expected,
        string $conversionType,
        string $currency,
        int $valueMinor,
        int $commissionMinor,
        ?CarbonImmutable $occurredAt,
        ?string $programId,
    ): bool {
        if ((string) $conversion->affiliate_id !== (string) $expected['affiliate_id']
            || $conversion->conversion_type !== $conversionType
            || mb_strtoupper((string) $conversion->commission_currency) !== mb_strtoupper($currency)
            || (int) $conversion->value_minor !== $valueMinor
            || (int) $conversion->commission_minor !== $commissionMinor
            || ! $this->sameOwner($conversion->owner_type, $conversion->owner_id, $expected['owner_type'], $expected['owner_id'])) {
            return false;
        }

        if ($programId !== null && (string) $conversion->affiliate_program_id !== $programId) {
            return false;
        }

        if ($occurredAt !== null && ($conversion->occurred_at === null || ! $conversion->occurred_at->utc()->equalTo($occurredAt))) {
            return false;
        }

        if (($expected['event_type'] ?? null) !== null && (string) $conversion->event_type !== (string) $expected['event_type']) {
            return false;
        }

        foreach (['source_ref', 'origin'] as $field) {
            if (($expected[$field] ?? null) !== null && (string) $conversion->getAttribute($field) !== (string) $expected[$field]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    private function matchesExpectedConversion(
        AffiliateConversion $conversion,
        array $expected,
        string $programId,
        string $conversionType,
        string $eventType,
        CarbonImmutable $occurredAt,
        string $currency,
        int $valueMinor,
        int $commissionMinor,
    ): bool {
        if ((string) $conversion->affiliate_id !== (string) $expected['affiliate_id']
            || $conversion->conversion_type !== $conversionType
            || (string) $conversion->affiliate_program_id !== $programId
            || $conversion->event_type !== $eventType
            || mb_strtoupper((string) $conversion->commission_currency) !== mb_strtoupper($currency)
            || (int) $conversion->value_minor !== $valueMinor
            || (int) $conversion->commission_minor !== $commissionMinor
            || $conversion->occurred_at === null
            || ! $conversion->occurred_at->utc()->equalTo($occurredAt)
            || ! $this->sameOwner($conversion->owner_type, $conversion->owner_id, $expected['owner_type'], $expected['owner_id'])) {
            return false;
        }

        foreach (['source_ref', 'origin'] as $field) {
            if (($expected[$field] ?? null) !== null && (string) $conversion->getAttribute($field) !== (string) $expected[$field]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $expected
     * @return array<string, mixed>
     */
    private function recoverIncorrectAmount(AffiliateReconciliationDiscrepancy $discrepancy, array $expected): array
    {
        $conversion = $this->lockedConversion($discrepancy, $expected);
        $guard = $this->adjustmentGuard($conversion, $expected);

        if ($guard !== null) {
            return $guard;
        }

        $adjustments = $this->effectiveAdjustments($conversion);
        $currentNetCommission = (int) $conversion->commission_minor + (int) $adjustments->sum('commission_minor');
        $currentNetValue = (int) $conversion->value_minor + (int) $adjustments->sum('value_minor');
        $targetCommission = (int) $expected['commission_minor'] - max(0, (int) ($expected['refunded_commission_minor'] ?? 0));
        $targetValue = (int) $expected['value_minor'] - max(0, (int) ($expected['refunded_value_minor'] ?? 0));
        $deltaCommission = $targetCommission - $currentNetCommission;
        $deltaValue = $targetValue - $currentNetValue;

        if ($targetCommission < 0 || $targetValue < 0) {
            return ['action' => 'unresolved', 'reason' => 'authoritative net terms are invalid'];
        }

        if ($deltaCommission === 0 && $deltaValue === 0) {
            return ['action' => 'already_correct', 'conversion_id' => (string) $conversion->getKey()];
        }

        return $this->createAdjustment($discrepancy, $conversion, $deltaCommission, $deltaValue, 'incorrect_amount_correction');
    }

    /**
     * @param  array<string, mixed>  $expected
     * @return array<string, mixed>
     */
    private function recoverMissingRefund(AffiliateReconciliationDiscrepancy $discrepancy, array $expected): array
    {
        $conversion = $this->lockedConversion($discrepancy, $expected);
        $guard = $this->adjustmentGuard($conversion, $expected);

        if ($guard !== null) {
            return $guard;
        }

        $targetCommission = max(0, (int) ($expected['refunded_commission_minor'] ?? 0));
        $targetValue = max(0, (int) ($expected['refunded_value_minor'] ?? 0));
        $qualifiedCommission = $this->qualifiedRefundMinor($conversion, 'commission_minor');
        $qualifiedValue = $this->qualifiedRefundMinor($conversion, 'value_minor');
        $deltaCommission = -max(0, $targetCommission - $qualifiedCommission);
        $deltaValue = -max(0, $targetValue - $qualifiedValue);
        $adjustments = $this->effectiveAdjustments($conversion);

        if ((int) $conversion->commission_minor + (int) $adjustments->sum('commission_minor') + $deltaCommission < 0
            || (int) $conversion->value_minor + (int) $adjustments->sum('value_minor') + $deltaValue < 0) {
            return ['action' => 'unresolved', 'reason' => 'refund exceeds current net conversion'];
        }

        if ($deltaCommission === 0 && $deltaValue === 0) {
            return ['action' => 'already_reversed', 'conversion_id' => (string) $conversion->getKey()];
        }

        return $this->createAdjustment($discrepancy, $conversion, $deltaCommission, $deltaValue, 'missing_refund_reversal');
    }

    /** @return array<string, mixed> */
    private function recoverOverdue(AffiliateReconciliationDiscrepancy $discrepancy): array
    {
        $conversionId = $discrepancy->conversion_id;

        if ($conversionId === null) {
            throw new LogicException('Overdue conversion discrepancy has no conversion identity.');
        }

        $conversion = AffiliateConversion::query()->forOwner()->whereKey($conversionId)->first();

        if ($conversion === null) {
            throw new LogicException('Overdue conversion could not be resolved.');
        }

        if ($conversion->status->equals(ApprovedConversion::class)
            || $conversion->status->equals(PaidConversion::class)
            || $conversion->status->equals(ReversedConversion::class)
            || $conversion->status->equals(RejectedConversion::class)) {
            return [
                'action' => 'already_settled',
                'conversion_id' => $conversionId,
                'status' => $conversion->status->getValue(),
            ];
        }

        if (! $this->maturity->mature($conversionId)) {
            throw new LogicException('Overdue conversion could not be matured; resolve its hold or qualification first.');
        }

        return ['action' => 'matured', 'conversion_id' => $conversionId];
    }

    /**
     * @param  array<string, mixed>  $expected
     * @return array<string, mixed>|null
     */
    private function adjustmentGuard(AffiliateConversion $conversion, array $expected): ?array
    {
        if ($conversion->accepted_external_leg_id !== null || $conversion->participation_grant_id !== null || $conversion->origin === VerifiedServicePosting::SOURCE) {
            return ['action' => 'unresolved', 'reason' => 'external posting requires authoritative correction', 'conversion_id' => (string) $conversion->getKey()];
        }

        if (mb_strtoupper((string) $conversion->commission_currency) !== mb_strtoupper((string) ($expected['currency'] ?? ''))) {
            return ['action' => 'unresolved', 'reason' => 'currency mismatch requires manual review', 'conversion_id' => (string) $conversion->getKey()];
        }

        if (($expected['program_id'] ?? null) !== null
            && (string) $conversion->affiliate_program_id !== (string) $expected['program_id']) {
            return ['action' => 'unresolved', 'reason' => 'program mismatch requires manual review', 'conversion_id' => (string) $conversion->getKey()];
        }

        foreach (['source_scope', 'source_ref', 'accepted_external_leg_id', 'event_type'] as $field) {
            if (($expected[$field] ?? null) !== null && (string) $conversion->getAttribute($field) !== (string) $expected[$field]) {
                return ['action' => 'unresolved', 'reason' => $field . ' mismatch requires manual review', 'conversion_id' => (string) $conversion->getKey()];
            }
        }

        if ($conversion->status->equals(RejectedConversion::class) || $conversion->status->equals(ReversedConversion::class)) {
            return ['action' => 'unresolved', 'reason' => 'conversion state cannot be adjusted', 'conversion_id' => (string) $conversion->getKey()];
        }

        return null;
    }

    /** @param array<string, mixed> $expected */
    private function lockedConversion(AffiliateReconciliationDiscrepancy $discrepancy, array $expected): AffiliateConversion
    {
        if ($discrepancy->conversion_id === null) {
            throw new LogicException('Discrepancy has no linked conversion to correct.');
        }

        $ownerType = $discrepancy->owner_type;
        $ownerId = $discrepancy->owner_id;
        $conversion = $this->ownerScopedConversions($ownerType, $ownerId)
            ->whereKey($discrepancy->conversion_id)
            ->lockForUpdate()
            ->firstOrFail();

        $conversion->assertNotReservedByOpenPayout();

        foreach ($this->adjustmentChildrenQuery($conversion)->lockForUpdate()->get() as $child) {
            $child->assertNotReservedByOpenPayout();
        }

        return $conversion;
    }

    /** @return array<string, mixed> */
    private function createAdjustment(AffiliateReconciliationDiscrepancy $discrepancy, AffiliateConversion $conversion, int $deltaCommission, int $deltaValue, string $reason): array
    {
        $adjustment = new AffiliateConversion;
        $adjustment->forceFill([
            'idempotency_key' => hash('sha256', implode('|', ['reconciliation-adjustment', $discrepancy->idempotency_key])),
            'affiliate_id' => $conversion->affiliate_id,
            'affiliate_code' => $conversion->affiliate_code,
            'affiliate_program_id' => $conversion->affiliate_program_id,
            'program_policy_version_id' => $conversion->program_policy_version_id,
            'customer_assignment_id' => $conversion->customer_assignment_id,
            'affiliate_link_id' => $conversion->affiliate_link_id,
            'affiliate_promotion_code_id' => $conversion->affiliate_promotion_code_id,
            'source_scope' => $conversion->source_scope,
            'source_ref' => $conversion->source_ref,
            'external_reference' => $conversion->external_reference,
            'conversion_type' => 'adjustment',
            'event_type' => $conversion->event_type,
            'parent_conversion_id' => $conversion->getKey(),
            'origin' => 'reconciliation',
            'subject_type' => $conversion->subject_type,
            'subject_key' => $conversion->subject_key,
            'subject_id' => $conversion->subject_id,
            'subject_instance' => $conversion->subject_instance,
            'subject_title_snapshot' => $conversion->subject_title_snapshot,
            'subtotal_minor' => $deltaValue,
            'value_minor' => $deltaValue,
            'commission_minor' => $deltaCommission,
            'commission_currency' => $conversion->commission_currency,
            'status' => $conversion->status->equals(PaidConversion::class) ? ApprovedConversion::class : $conversion->status::class,
            'channel' => $conversion->channel,
            'owner_type' => $conversion->owner_type,
            'owner_id' => $conversion->owner_id,
            'occurred_at' => CarbonImmutable::now(),
            'metadata' => array_merge($conversion->metadata ?? [], [
                'reconciliation_discrepancy_id' => (string) $discrepancy->getKey(),
                'reconciliation_reason' => $reason,
            ]),
        ]);

        try {
            $adjustment->getConnection()->transaction(function () use ($adjustment): void {
                if (! $adjustment->save()) {
                    throw new LogicException('Reconciliation adjustment creation was cancelled.');
                }
            }, attempts: 1);
        } catch (UniqueConstraintViolationException) {
            $existing = AffiliateConversion::query()->withoutOwnerScope()->where('idempotency_key', $adjustment->idempotency_key)->firstOrFail();

            return ['action' => 'already_adjusted', 'conversion_id' => (string) $existing->getKey()];
        }

        $this->accounting->applyAdjustment($adjustment, $conversion);
        app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $conversion->getKey());

        return ['action' => 'created_adjustment', 'adjustment_id' => (string) $adjustment->getKey(), 'conversion_id' => (string) $conversion->getKey()];
    }

    /** @return Collection<int, AffiliateConversion> */
    private function effectiveAdjustments(AffiliateConversion $conversion)
    {
        return $this->adjustmentChildrenQuery($conversion)->get();
    }

    private function qualifiedRefundMinor(AffiliateConversion $conversion, string $column): int
    {
        if (! in_array($column, ['commission_minor', 'value_minor'], true)) {
            throw new LogicException('Unsupported refund column.');
        }

        $total = 0;

        foreach ($this->adjustmentChildrenQuery($conversion)->get([$column]) as $child) {
            $amount = (int) $child->getAttribute($column);

            if ($amount < 0) {
                $total += abs($amount);
            }
        }

        return $total;
    }

    /** @return Builder<AffiliateConversion> */
    private function adjustmentChildrenQuery(AffiliateConversion $conversion): Builder
    {
        $query = AffiliateConversion::query()
            ->withoutOwnerScope()
            ->where('parent_conversion_id', $conversion->getKey())
            ->where('conversion_type', 'adjustment')
            ->where('affiliate_id', $conversion->affiliate_id)
            ->whereIn('status', self::EFFECTIVE_ADJUSTMENT_STATUSES)
            ->whereRaw('UPPER(commission_currency) = ?', [mb_strtoupper((string) $conversion->commission_currency)])
            ->where('payer_reference', (string) $conversion->payer_reference);

        if ($conversion->owner_type === null || $conversion->owner_id === null) {
            $query->whereNull('owner_type')->whereNull('owner_id');
        } else {
            $query->where('owner_type', $conversion->owner_type)->where('owner_id', (string) $conversion->owner_id);
        }

        return $query;
    }

    /** @return Builder<AffiliateConversion> */
    private function ownerScopedConversions(?string $ownerType, string | int | null $ownerId): Builder
    {
        $query = AffiliateConversion::query()->withoutOwnerScope();

        if ($ownerType === null || $ownerId === null) {
            return $query->whereNull('owner_type')->whereNull('owner_id');
        }

        return $query->where('owner_type', $ownerType)->where('owner_id', (string) $ownerId);
    }

    private function sameOwner(?string $leftType, string | int | null $leftId, ?string $rightType, string | int | null $rightId): bool
    {
        if ($leftType !== $rightType) {
            return false;
        }

        return ($leftId === null ? null : (string) $leftId) === ($rightId === null ? null : (string) $rightId);
    }

    private function canonicalJson(mixed $value): string
    {
        $normalize = static function (mixed $item) use (&$normalize): mixed {
            if (! is_array($item)) {
                return $item;
            }

            if (array_is_list($item)) {
                return array_map($normalize, $item);
            }

            ksort($item, SORT_STRING);

            return array_map($normalize, $item);
        };

        return json_encode($normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

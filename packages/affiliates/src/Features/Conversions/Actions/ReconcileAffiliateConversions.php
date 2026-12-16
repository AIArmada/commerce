<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\AuthoritativeConversionSource;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionMaturity;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReconciliation;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateReconciliationDiscrepancy;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\States\QualifiedConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use LogicException;

final readonly class ReconcileAffiliateConversions implements ConversionReconciliation
{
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

        $created += $this->reconcileOverdue();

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
                ->forOwner(includeGlobal: true)
                ->whereKey($discrepancyId)
                ->lockForUpdate()
                ->firstOrFail();

            $owner = OwnerContext::fromTypeAndId($discrepancy->owner_type, $discrepancy->owner_id);

            return OwnerContext::withOwner($owner, function () use ($discrepancy, $evidenceClaimId): array {
                if ($discrepancy->status === 'resolved') {
                    return is_array($discrepancy->resolution) ? $discrepancy->resolution : ['already_resolved' => true];
                }

                $resolution = match ($discrepancy->kind) {
                    'missing_conversion' => $this->recoverMissingConversion($discrepancy),
                    'incorrect_amount' => $this->recoverIncorrectAmount($discrepancy),
                    'missing_refund_reversal' => $this->recoverMissingRefund($discrepancy),
                    'overdue_processing' => $this->recoverOverdue($discrepancy),
                    'duplicate_conversion' => throw new LogicException('Duplicate conversions require manual review; no automatic recovery is safe.'),
                    default => throw new LogicException("Unknown discrepancy kind [{$discrepancy->kind}]."),
                };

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

        return [
            'external_reference' => mb_trim($row['external_reference']),
            'affiliate_id' => mb_trim($row['affiliate_id']),
            'value_minor' => (int) $row['value_minor'],
            'commission_minor' => (int) $row['commission_minor'],
            'currency' => mb_strtoupper(mb_trim($row['currency'])),
            'refunded_value_minor' => isset($row['refunded_value_minor']) && is_numeric($row['refunded_value_minor']) ? (int) $row['refunded_value_minor'] : null,
            'refunded_commission_minor' => isset($row['refunded_commission_minor']) && is_numeric($row['refunded_commission_minor']) ? (int) $row['refunded_commission_minor'] : null,
            'occurred_at' => is_string($row['occurred_at'] ?? null) ? $row['occurred_at'] : null,
            'owner_type' => is_string($row['owner_type'] ?? null) ? $row['owner_type'] : null,
            'owner_id' => isset($row['owner_id']) && is_numeric($row['owner_id']) ? (string) $row['owner_id'] : (is_string($row['owner_id'] ?? null) ? $row['owner_id'] : null),
        ];
    }

    /** @param array<string, mixed> $expected */
    private function reconcileRow(array $expected): int
    {
        $purchases = AffiliateConversion::query()
            ->forOwner(includeGlobal: true)
            ->where('external_reference', $expected['external_reference'])
            ->where('affiliate_id', $expected['affiliate_id'])
            ->where('conversion_type', 'purchase')
            ->get();

        $active = $purchases->filter(fn (AffiliateConversion $c): bool => ! $c->status->equals(RejectedConversion::class));

        if ($active->count() > 1) {
            return (int) $this->recordDiscrepancy('duplicate_conversion', $expected, [
                'conversion_ids' => $active->map(static fn (AffiliateConversion $c): string => (string) $c->getKey())->all(),
                'count' => $active->count(),
            ], $active->first());
        }

        $conversion = $active->first();

        if ($conversion === null) {
            return (int) $this->recordDiscrepancy('missing_conversion', $expected, null, null);
        }

        $adjustments = AffiliateConversion::query()
            ->where('parent_conversion_id', $conversion->getKey())
            ->where('conversion_type', 'adjustment')
            ->get();

        $netCommission = (int) $conversion->commission_minor + (int) $adjustments->sum('commission_minor');
        $isReversed = $conversion->status->equals(ReversedConversion::class);

        if (! $isReversed && $netCommission !== $expected['commission_minor']) {
            return (int) $this->recordDiscrepancy('incorrect_amount', $expected, [
                'net_commission_minor' => $netCommission,
                'conversion_id' => (string) $conversion->getKey(),
            ], $conversion);
        }

        $expectedRefund = $expected['refunded_commission_minor'];

        if (! $isReversed && $expectedRefund !== null && $expectedRefund > 0) {
            $reversedCommission = abs((int) $adjustments->sum('commission_minor'));

            if ($reversedCommission < $expectedRefund) {
                return (int) $this->recordDiscrepancy('missing_refund_reversal', $expected, [
                    'reversed_commission_minor' => $reversedCommission,
                    'expected_refunded_commission_minor' => $expectedRefund,
                    'conversion_id' => (string) $conversion->getKey(),
                ], $conversion);
            }
        }

        return 0;
    }

    private function reconcileOverdue(): int
    {
        $created = 0;
        $now = CarbonImmutable::now();

        $overdue = AffiliateConversion::query()
            ->forOwner(includeGlobal: true)
            ->where('status', QualifiedConversion::value())
            ->whereNull('parent_conversion_id')
            ->whereNotNull('mature_at')
            ->where('mature_at', '<=', $now)
            ->get();

        foreach ($overdue as $conversion) {
            $owner = OwnerContext::fromTypeAndId($conversion->owner_type, $conversion->owner_id);

            $created += OwnerContext::withOwner($owner, function () use ($conversion, $now): int {
                $expected = [
                    'external_reference' => $conversion->external_reference,
                    'affiliate_id' => (string) $conversion->affiliate_id,
                    'value_minor' => (int) $conversion->value_minor,
                    'commission_minor' => (int) $conversion->commission_minor,
                    'currency' => (string) $conversion->commission_currency,
                    'refunded_value_minor' => null,
                    'refunded_commission_minor' => null,
                    'occurred_at' => $conversion->occurred_at?->toIso8601String(),
                    'owner_type' => $conversion->owner_type,
                    'owner_id' => $conversion->owner_id === null ? null : (string) $conversion->owner_id,
                ];

                return (int) $this->recordDiscrepancy('overdue_processing', $expected, [
                    'mature_at' => $conversion->mature_at?->toIso8601String(),
                    'detected_at' => $now->toIso8601String(),
                    'conversion_id' => (string) $conversion->getKey(),
                ], $conversion);
            });
        }

        return $created;
    }

    /**
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>|null  $actual
     */
    private function recordDiscrepancy(string $kind, array $expected, ?array $actual, ?AffiliateConversion $conversion): bool
    {
        $ownerType = $conversion !== null ? $conversion->owner_type : ($expected['owner_type'] ?? null);
        $ownerId = $conversion !== null && $conversion->owner_id !== null
            ? (string) $conversion->owner_id
            : ($expected['owner_id'] ?? null);

        $idempotencyKey = hash('sha256', implode('|', [
            $kind,
            $ownerType ?? 'global',
            $ownerId ?? 'global',
            (string) ($expected['external_reference'] ?? ''),
            (string) ($expected['affiliate_id'] ?? ''),
            $conversion === null ? '' : (string) $conversion->getKey(),
        ]));

        $existing = AffiliateReconciliationDiscrepancy::query()
            ->forOwner(includeGlobal: true)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return false;
        }

        $discrepancy = new AffiliateReconciliationDiscrepancy;
        $discrepancy->forceFill([
            'kind' => $kind,
            'status' => 'open',
            'conversion_id' => $conversion === null ? null : (string) $conversion->getKey(),
            'affiliate_id' => isset($expected['affiliate_id']) && is_string($expected['affiliate_id']) ? $expected['affiliate_id'] : ($conversion?->affiliate_id),
            'external_reference' => isset($expected['external_reference']) && is_string($expected['external_reference']) ? $expected['external_reference'] : null,
            'idempotency_key' => $idempotencyKey,
            'expected' => $expected,
            'actual' => $actual,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
        ]);

        try {
            $discrepancy->save();
        } catch (QueryException $exception) {
            if ((string) ($exception->errorInfo[0] ?? $exception->getCode()) === '23505') {
                return false;
            }

            throw $exception;
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function recoverMissingConversion(AffiliateReconciliationDiscrepancy $discrepancy): array
    {
        $expected = $discrepancy->expected ?? [];
        $affiliateId = $expected['affiliate_id'] ?? $discrepancy->affiliate_id;

        if (! is_string($affiliateId) || $affiliateId === '') {
            throw new LogicException('Missing-conversion recovery requires authoritative affiliate evidence.');
        }

        $affiliate = Affiliate::query()->forOwner(includeGlobal: true)->find($affiliateId);

        if ($affiliate === null) {
            throw new LogicException('Authoritative affiliate evidence does not resolve to a known affiliate.');
        }

        $conversion = new AffiliateConversion;
        $conversion->forceFill([
            'idempotency_key' => hash('sha256', implode('|', ['reconciliation-recovery', $discrepancy->idempotency_key])),
            'affiliate_id' => $affiliateId,
            'affiliate_code' => (string) $affiliate->code,
            'affiliate_program_id' => isset($expected['program_id']) && is_string($expected['program_id']) ? $expected['program_id'] : null,
            'external_reference' => $discrepancy->external_reference,
            'conversion_type' => 'purchase',
            'event_type' => 'purchase',
            'origin' => 'reconciliation',
            'subtotal_minor' => (int) ($expected['value_minor'] ?? 0),
            'value_minor' => (int) ($expected['value_minor'] ?? 0),
            'commission_minor' => (int) ($expected['commission_minor'] ?? 0),
            'commission_currency' => mb_strtoupper((string) ($expected['currency'] ?? $affiliate->currency ?? 'MYR')),
            'status' => PendingConversion::class,
            'owner_type' => $discrepancy->owner_type,
            'owner_id' => $discrepancy->owner_id,
            'occurred_at' => isset($expected['occurred_at']) && is_string($expected['occurred_at']) ? CarbonImmutable::parse($expected['occurred_at']) : CarbonImmutable::now(),
            'metadata' => [
                'reconciliation_discrepancy_id' => (string) $discrepancy->getKey(),
                'recovered_from_evidence' => $expected,
            ],
        ]);

        try {
            $conversion->getConnection()->transaction(function () use ($conversion): void {
                if (! $conversion->save()) {
                    throw new LogicException('Reconciliation recovery conversion creation was cancelled.');
                }
            }, attempts: 1);
        } catch (QueryException $exception) {
            if ((string) ($exception->errorInfo[0] ?? $exception->getCode()) !== '23505') {
                throw $exception;
            }

            $existing = AffiliateConversion::query()->where('idempotency_key', $conversion->idempotency_key)->firstOrFail();

            return ['action' => 'already_recovered', 'conversion_id' => (string) $existing->getKey()];
        }

        $this->accounting->handle($conversion);

        return ['action' => 'created_conversion', 'conversion_id' => (string) $conversion->getKey()];
    }

    /** @return array<string, mixed> */
    private function recoverIncorrectAmount(AffiliateReconciliationDiscrepancy $discrepancy): array
    {
        $expected = $discrepancy->expected ?? [];
        $conversion = $this->lockedConversion($discrepancy);

        $adjustments = AffiliateConversion::query()
            ->where('parent_conversion_id', $conversion->getKey())
            ->where('conversion_type', 'adjustment')
            ->lockForUpdate()
            ->get();

        $net = (int) $conversion->commission_minor + (int) $adjustments->sum('commission_minor');
        $delta = (int) ($expected['commission_minor'] ?? 0) - $net;

        if ($delta === 0) {
            return ['action' => 'already_correct', 'conversion_id' => (string) $conversion->getKey()];
        }

        return $this->createAdjustment($discrepancy, $conversion, $delta, 0, 'incorrect_amount_correction');
    }

    /** @return array<string, mixed> */
    private function recoverMissingRefund(AffiliateReconciliationDiscrepancy $discrepancy): array
    {
        $expected = $discrepancy->expected ?? [];
        $conversion = $this->lockedConversion($discrepancy);

        $adjustments = AffiliateConversion::query()
            ->where('parent_conversion_id', $conversion->getKey())
            ->where('conversion_type', 'adjustment')
            ->lockForUpdate()
            ->get();

        $alreadyReversed = abs((int) $adjustments->sum('commission_minor'));
        $target = (int) ($expected['refunded_commission_minor'] ?? 0);
        $delta = -max(0, $target - $alreadyReversed);

        if ($delta === 0) {
            return ['action' => 'already_reversed', 'conversion_id' => (string) $conversion->getKey()];
        }

        $valueDelta = isset($expected['refunded_value_minor']) && is_numeric($expected['refunded_value_minor'])
            ? -abs(((int) $expected['refunded_value_minor']) - abs((int) $adjustments->sum('value_minor')))
            : 0;

        return $this->createAdjustment($discrepancy, $conversion, $delta, $valueDelta, 'missing_refund_reversal');
    }

    /** @return array<string, mixed> */
    private function recoverOverdue(AffiliateReconciliationDiscrepancy $discrepancy): array
    {
        $conversionId = $discrepancy->conversion_id;

        if ($conversionId === null || ! $this->maturity->mature($conversionId)) {
            throw new LogicException('Overdue conversion could not be matured; resolve its hold or qualification first.');
        }

        return ['action' => 'matured', 'conversion_id' => $conversionId];
    }

    private function lockedConversion(AffiliateReconciliationDiscrepancy $discrepancy): AffiliateConversion
    {
        if ($discrepancy->conversion_id === null) {
            throw new LogicException('Discrepancy has no linked conversion to correct.');
        }

        $conversion = AffiliateConversion::forOwner()
            ->whereKey($discrepancy->conversion_id)
            ->lockForUpdate()
            ->firstOrFail();

        $conversion->assertNotReservedByOpenPayout();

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
        } catch (QueryException $exception) {
            if ((string) ($exception->errorInfo[0] ?? $exception->getCode()) !== '23505') {
                throw $exception;
            }

            $existing = AffiliateConversion::query()->where('idempotency_key', $adjustment->idempotency_key)->firstOrFail();

            return ['action' => 'already_adjusted', 'conversion_id' => (string) $existing->getKey()];
        }

        $this->accounting->applyAdjustment($adjustment, $conversion);

        return ['action' => 'created_adjustment', 'adjustment_id' => (string) $adjustment->getKey(), 'conversion_id' => (string) $conversion->getKey()];
    }
}

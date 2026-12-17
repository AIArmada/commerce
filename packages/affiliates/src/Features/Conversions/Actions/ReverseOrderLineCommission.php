<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\BudgetCommitmentGuard;
use AIArmada\Affiliates\Features\Conversions\Api\OrderLineRefundReversal;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversionLine;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use LogicException;

final readonly class ReverseOrderLineCommission implements OrderLineRefundReversal
{
    public function __construct(private ApplyConversionAccounting $accounting) {}

    public function reverseLines(string $conversionId, array $refundedLines, string $refundReference): ?AffiliateConversion
    {
        if ($refundedLines === [] || mb_trim($refundReference) === '') {
            throw new InvalidArgumentException('Line refunds require at least one refunded line and a refund reference.');
        }

        $connection = (new AffiliateConversion)->getConnection();

        return $connection->transaction(function () use ($conversionId, $refundedLines, $refundReference): ?AffiliateConversion {
            $locked = AffiliateConversion::forOwner()
                ->whereKey($conversionId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->conversion_type === 'adjustment' || $locked->status->equals(ReversedConversion::class) || $locked->status->equals(RejectedConversion::class)) {
                throw new InvalidArgumentException('Line refunds apply to the original conversion, not its adjustments or reversals.');
            }

            $idempotencyKey = hash('sha256', implode('|', [
                'line-refund',
                (string) $locked->getKey(),
                mb_trim($refundReference),
            ]));

            $existing = AffiliateConversion::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing instanceof AffiliateConversion) {
                return $existing;
            }

            $priorAdjustments = AffiliateConversion::query()
                ->where('parent_conversion_id', $locked->getKey())
                ->where('conversion_type', 'adjustment')
                ->whereIn('status', ['pending', 'qualified', 'approved', 'paid'])
                ->where('affiliate_id', $locked->affiliate_id)
                ->where('owner_type', $locked->owner_type)
                ->where('owner_id', $locked->owner_id)
                ->where('payer_reference', $locked->payer_reference)
                ->where('commission_currency', $locked->commission_currency)
                ->lockForUpdate()
                ->get();

            [$deltaBasis, $deltaCommission, $lineEvidence, $fullLineRefund] = $this->computeDeltas($locked, $priorAdjustments, $refundedLines);

            if ($lineEvidence === []) {
                return null;
            }

            $locked->assertNotReservedByOpenPayout();

            foreach ($priorAdjustments as $prior) {
                $prior->assertNotReservedByOpenPayout();
            }

            if ($deltaCommission > 0 || $deltaBasis > 0) {
                throw new InvalidArgumentException('Line refund deltas must not be positive.');
            }

            $netCommission = (int) $locked->commission_minor + (int) $priorAdjustments->sum('commission_minor') + $deltaCommission;
            $netBasis = (int) $locked->value_minor + (int) $priorAdjustments->sum('value_minor') + $deltaBasis;

            if ($netCommission < 0 || $netBasis < 0) {
                throw new InvalidArgumentException('Line refunds cannot exceed the original conversion basis or commission.');
            }

            $adjustment = new AffiliateConversion;
            $adjustment->forceFill([
                'idempotency_key' => $idempotencyKey,
                'affiliate_id' => $locked->affiliate_id,
                'affiliate_code' => $locked->affiliate_code,
                'affiliate_program_id' => $locked->affiliate_program_id,
                'program_policy_version_id' => $locked->program_policy_version_id,
                'customer_assignment_id' => $locked->customer_assignment_id,
                'participation_grant_id' => $locked->participation_grant_id,
                'accepted_external_leg_id' => $locked->accepted_external_leg_id,
                'affiliate_link_id' => $locked->affiliate_link_id,
                'affiliate_promotion_code_id' => $locked->affiliate_promotion_code_id,
                'source_scope' => $locked->source_scope,
                'source_ref' => $locked->source_ref,
                'external_reference' => $locked->external_reference,
                'conversion_type' => 'adjustment',
                'event_type' => $locked->event_type,
                'parent_conversion_id' => $locked->getKey(),
                'origin' => $locked->origin,
                'subject_type' => $locked->subject_type,
                'subject_key' => $locked->subject_key,
                'subject_id' => $locked->subject_id,
                'subject_instance' => $locked->subject_instance,
                'subject_title_snapshot' => $locked->subject_title_snapshot,
                'subtotal_minor' => $deltaBasis,
                'value_minor' => $deltaBasis,
                'commission_minor' => $deltaCommission,
                'commission_currency' => $locked->commission_currency,
                'status' => $locked->status->equals(PaidConversion::class)
                    ? ApprovedConversion::class
                    : $locked->status::class,
                'channel' => $locked->channel,
                'owner_type' => $locked->owner_type,
                'owner_id' => $locked->owner_id,
                'occurred_at' => CarbonImmutable::now(),
                'metadata' => array_merge($locked->metadata ?? [], [
                    'line_refund_reference' => mb_trim($refundReference),
                    'line_refunds' => $lineEvidence,
                ]),
            ]);

            try {
                $adjustment->getConnection()->transaction(function () use ($adjustment): void {
                    if (! $adjustment->save()) {
                        throw new LogicException('Line refund adjustment creation was cancelled.');
                    }
                }, attempts: 1);
            } catch (QueryException $exception) {
                if ((string) ($exception->errorInfo[0] ?? $exception->getCode()) !== '23505') {
                    throw $exception;
                }

                return AffiliateConversion::query()->where('idempotency_key', $idempotencyKey)->first();
            }

            $this->accounting->applyAdjustment($adjustment, $locked);
            app(BudgetCommitmentGuard::class)->syncAdjustmentRelease((string) $locked->getKey(), $fullLineRefund);

            return $adjustment->refresh();
        }, attempts: 3);
    }

    /**
     * @param  iterable<AffiliateConversion>  $priorAdjustments
     * @param  list<array<string, mixed>>  $refundedLines
     * @return array{int, int, list<array<string, mixed>>, bool}
     */
    private function computeDeltas(AffiliateConversion $locked, iterable $priorAdjustments, array $refundedLines): array
    {
        $alreadyRefunded = [];

        foreach ($priorAdjustments as $prior) {
            foreach ((array) ($prior->metadata['line_refunds'] ?? []) as $evidence) {
                if (! is_array($evidence) || ! is_string($evidence['order_line_key'] ?? null)) {
                    continue;
                }

                $key = $evidence['order_line_key'];
                $alreadyRefunded[$key] = [
                    'quantity' => ($alreadyRefunded[$key]['quantity'] ?? 0) + (int) ($evidence['refunded_quantity'] ?? 0),
                    'commission_minor' => ($alreadyRefunded[$key]['commission_minor'] ?? 0) + (int) ($evidence['commission_reversed_minor'] ?? 0),
                    'basis_minor' => ($alreadyRefunded[$key]['basis_minor'] ?? 0) + (int) ($evidence['basis_reversed_minor'] ?? 0),
                ];
            }
        }

        $requested = [];

        foreach ($refundedLines as $refunded) {
            $key = $refunded['order_line_key'] ?? null;
            $quantity = $refunded['quantity'] ?? null;

            if (! is_string($key) || $key === '' || ! is_int($quantity) || $quantity < 1) {
                throw new InvalidArgumentException('Each refunded line requires an order line key and a positive quantity.');
            }

            $requested[$key] = ($requested[$key] ?? 0) + $quantity;
        }

        $deltaBasis = 0;
        $deltaCommission = 0;
        $evidence = [];

        foreach ($requested as $key => $quantity) {
            $line = AffiliateConversionLine::query()
                ->where('conversion_id', $locked->getKey())
                ->where('order_line_key', $key)
                ->first();

            if ($line === null) {
                throw new InvalidArgumentException("Conversion has no line [{$key}] to refund.");
            }

            $priorQuantity = $alreadyRefunded[$key]['quantity'] ?? 0;
            $cumulativeQuantity = $priorQuantity + $quantity;

            if ($cumulativeQuantity > (int) $line->quantity) {
                throw new InvalidArgumentException("Refunded quantity for line [{$key}] exceeds the purchased quantity.");
            }

            if (! $line->is_eligible) {
                continue;
            }

            $targetCommission = self::proportional((int) $line->commission_minor, $cumulativeQuantity, (int) $line->quantity);
            $targetBasis = self::proportional((int) $line->basis_minor, $cumulativeQuantity, (int) $line->quantity);
            $commissionDelta = $targetCommission - (int) ($alreadyRefunded[$key]['commission_minor'] ?? 0);
            $basisDelta = $targetBasis - (int) ($alreadyRefunded[$key]['basis_minor'] ?? 0);

            $deltaCommission -= $commissionDelta;
            $deltaBasis -= $basisDelta;

            $evidence[] = [
                'order_line_key' => $key,
                'refunded_quantity' => $quantity,
                'cumulative_refunded_quantity' => $cumulativeQuantity,
                'basis_reversed_minor' => $basisDelta,
                'commission_reversed_minor' => $commissionDelta,
                'original_basis_minor' => (int) $line->basis_minor,
                'original_commission_minor' => (int) $line->commission_minor,
            ];
        }

        $eligibleLines = AffiliateConversionLine::query()
            ->where('conversion_id', $locked->getKey())
            ->where('is_eligible', true)
            ->get(['order_line_key', 'quantity']);
        $fullLineRefund = $eligibleLines->isNotEmpty();

        foreach ($eligibleLines as $line) {
            $lineKey = (string) $line->order_line_key;
            $refundedQuantity = (int) ($alreadyRefunded[$lineKey]['quantity'] ?? 0) + (int) ($requested[$lineKey] ?? 0);

            if ($refundedQuantity < (int) $line->quantity) {
                $fullLineRefund = false;

                break;
            }
        }

        return [$deltaBasis, $deltaCommission, $evidence, $fullLineRefund];
    }

    private static function proportional(int $amountMinor, int $numeratorQuantity, int $denominatorQuantity): int
    {
        if ($denominatorQuantity < 1) {
            throw new LogicException('Conversion line quantity must be positive.');
        }

        return BigDecimal::of($amountMinor)
            ->multipliedBy($numeratorQuantity)
            ->dividedBy($denominatorQuantity, 0, RoundingMode::HalfUp)
            ->toInt();
    }
}

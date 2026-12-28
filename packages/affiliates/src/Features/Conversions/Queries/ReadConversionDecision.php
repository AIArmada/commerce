<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Queries;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionLineSchedule;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionSchedule;
use AIArmada\Affiliates\Features\Conversions\Actions\RecordConversionDecision;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionDecisionReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionDecisionRecord;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversionDecision;
use AIArmada\Affiliates\Features\Conversions\Support\MinorApportioner;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Brick\Math\Exception\IntegerOverflowException;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ReadConversionDecision implements ConversionDecisionReader
{
    public function decisionFor(string $conversionId, ?string $affiliateId = null): ?ConversionDecisionRecord
    {
        if (! Str::isUuid($conversionId)) {
            return null;
        }

        $decision = AffiliateConversionDecision::query()
            ->forOwner(includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal)
            ->where('conversion_id', $conversionId)
            ->first();

        if ($decision === null) {
            return null;
        }

        if ($affiliateId !== null && (string) $decision->affiliate_id !== $affiliateId) {
            return null;
        }

        return ConversionDecisionRecord::fromModel($decision);
    }

    public function replay(string $conversionId): array
    {
        $record = $this->decisionFor($conversionId);

        if ($record === null || $record->snapshot === null) {
            return ['hash_matches' => false, 'commission_matches' => false, 'expected_commission_minor' => null, 'stored_commission_minor' => null];
        }

        $hashMatches = hash_equals($record->replayHash, RecordConversionDecision::hash($record->snapshot));
        $expected = $this->expectedPortionCommission($record->snapshot);
        $conversion = AffiliateConversion::query()
            ->forOwner(includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal)
            ->whereKey($conversionId)
            ->first();

        return [
            'hash_matches' => $hashMatches,
            'commission_matches' => $expected !== null && $expected === $record->commissionMinor
                && $conversion !== null && $conversion->commission_minor === $expected
                && $conversion->affiliate_id === $record->affiliateId && $conversion->commission_currency === $record->currency
                && $this->lineAllocationsMatch($conversion, $record->snapshot),
            'expected_commission_minor' => $expected,
            'stored_commission_minor' => $record->commissionMinor,
        ];
    }

    /** @param array<string, mixed> $snapshot */
    private function expectedPortionCommission(array $snapshot): ?int
    {
        $mode = $snapshot['mode'] ?? null;
        $params = is_array($snapshot['mode_params'] ?? null) ? $snapshot['mode_params'] : [];
        $weights = $snapshot['allocation_weights'] ?? null;
        $index = $snapshot['allocation_index'] ?? null;

        if (! is_array($weights) || ! array_is_list($weights) || ! is_int($index) || ! array_key_exists($index, $weights)) {
            return null;
        }

        foreach ($weights as $weight) {
            if (! is_numeric($weight) || (float) $weight < 0.0) {
                return null;
            }
        }

        $full = match ($mode) {
            'non_commercial' => 0,
            'explicit' => $this->clamp((int) ($params['commission_minor'] ?? 0), $params),
            'voucher_override', 'affiliate_default' => $this->priceFromParams($params),
            'schedule' => $this->scheduleFinal($params),
            'schedule_lines' => $this->scheduleLinesFinal($params, $snapshot),
            default => null,
        };

        if ($full === null || $full !== ($snapshot['full_commission_minor'] ?? null)) {
            return null;
        }

        $shares = MinorApportioner::apportionWeightedTotals(array_map(static fn (mixed $weight): float => $full * (float) $weight, $weights));

        return $shares[$index];
    }

    /** @param array<string, mixed> $params */
    private function scheduleFinal(array $params): ?int
    {
        $schedule = $params['schedule'] ?? null;
        $base = $params['base_amount_minor'] ?? null;

        if (! is_array($schedule) || ! is_numeric($base)) {
            return null;
        }

        try {
            return CommissionSchedule::fromArray($schedule)->evaluate((int) $base)['final'];
        } catch (InvalidArgumentException | IntegerOverflowException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $snapshot
     */
    private function scheduleLinesFinal(array $params, array $snapshot): ?int
    {
        $lines = $params['lines'] ?? null;
        $schedule = $params['schedule_metadata'] ?? null;
        $basisLines = $snapshot['line_calculation']['lines'] ?? null;

        if (! is_array($lines) || ! is_array($schedule) || ! is_array($basisLines) || count($lines) !== count($basisLines)) {
            return null;
        }

        $defaultType = CommissionType::tryFrom((string) ($schedule['default_type'] ?? ''));
        $defaultValue = $schedule['default_value'] ?? null;
        $tier = $schedule['tier_rate'] ?? null;
        $promotions = $schedule['promotions'] ?? null;
        $minimum = $schedule['minimum_minor'] ?? null;
        $maximum = $schedule['maximum_minor'] ?? null;

        if ($defaultType === null || ! is_int($defaultValue) || ($tier !== null && ! is_int($tier))
            || ! is_array($promotions) || ! is_int($minimum) || ($maximum !== null && ! is_int($maximum))) {
            return null;
        }

        $acceptedPromotions = [];

        foreach ($promotions as $promotion) {
            if (! is_array($promotion) || ! is_string($promotion['type'] ?? null) || ! is_int($promotion['value'] ?? null)) {
                return null;
            }

            $acceptedPromotions[] = ['type' => $promotion['type'], 'value' => $promotion['value']];
        }

        $terms = [];
        $eligiblePositions = [];
        $weights = [];
        $eligible = [];

        foreach (array_values($lines) as $index => $line) {
            $basisLine = $basisLines[$index] ?? null;

            if (! is_array($line) || ! is_array($basisLine) || ($line['key'] ?? null) !== ($basisLine['key'] ?? null)) {
                return null;
            }

            $eligible[$index] = ($basisLine['is_eligible'] ?? false) === true;
            $basis = $eligible[$index] ? (int) ($basisLine['basis_minor'] ?? 0) : 0;
            $weights[] = (float) $basis;

            if (($line['basis_minor'] ?? null) !== $basis) {
                return null;
            }

            if ($eligible[$index]) {
                $type = CommissionType::tryFrom((string) ($line['commission_type'] ?? ''));
                $value = $line['commission_value'] ?? null;
                $ruleId = $line['rule_id'] ?? null;

                if ($type === null || ! is_int($value) || ($ruleId !== null && ! is_string($ruleId))) {
                    return null;
                }

                $eligiblePositions[$index] = count($terms);
                $terms[] = [
                    'key' => (string) ($line['key'] ?? ''),
                    'basis_minor' => $basis,
                    'type' => $type,
                    'value' => $value,
                    'rule_id' => $ruleId,
                ];
            }
        }

        try {
            $evaluation = new CommissionLineSchedule(
                defaultType: $defaultType,
                defaultValue: $defaultValue,
                tierRate: $tier,
                promotions: $acceptedPromotions,
                minimum: $minimum,
                maximum: $maximum,
                lines: $terms,
            )->evaluate();
        } catch (InvalidArgumentException | IntegerOverflowException) {
            return null;
        }

        if ($evaluation['promotion'] !== ($params['promotion_total_minor'] ?? null)) {
            return null;
        }

        $subtotals = [];

        foreach (array_values($lines) as $index => $line) {
            if ($eligible[$index]) {
                $evaluated = $evaluation['lines'][$eligiblePositions[$index]];

                if (($line['base_minor'] ?? null) !== $evaluated['base_minor'] || ($line['volume_minor'] ?? null) !== $evaluated['volume_minor']) {
                    return null;
                }

                $subtotals[$index] = $evaluated['base_minor'] + $evaluated['volume_minor'];
            } else {
                if (($line['base_minor'] ?? null) !== 0 || ($line['volume_minor'] ?? null) !== 0) {
                    return null;
                }

                $subtotals[$index] = 0;
            }
        }

        $promotion = $evaluation['promotion'];
        $totalWeight = array_sum($weights);
        $shares = $promotion === 0 ? array_fill(0, count($weights), 0) : MinorApportioner::apportionWeightedTotals(array_map(
            static fn (float $weight): float => $totalWeight > 0 ? $promotion * $weight / $totalWeight : 0.0,
            $weights,
        ));

        foreach ($subtotals as $index => $subtotal) {
            if (($lines[$index]['promotion_minor'] ?? null) !== $shares[$index]) {
                return null;
            }

            $subtotals[$index] = $subtotal + $shares[$index];
        }

        $final = $evaluation['final'];
        $sum = array_sum($subtotals);

        if ($sum !== $final) {
            if ($sum > 0) {
                $subtotals = MinorApportioner::apportionWeightedTotals(array_values(array_map(static fn (int $subtotal): float => $final * $subtotal / $sum, $subtotals)));
            } else {
                $subtotals = array_fill(0, count($weights), 0);
                $largest = null;

                foreach ($weights as $index => $weight) {
                    if ($eligible[$index] && ($largest === null || $weight > $weights[$largest])) {
                        $largest = $index;
                    }
                }

                if ($largest === null) {
                    return null;
                }

                $subtotals[$largest] = $final;
            }
        }

        foreach ($subtotals as $index => $subtotal) {
            if (($lines[$index]['commission_minor'] ?? null) !== $subtotal) {
                return null;
            }
        }

        return $final === ($params['final_total_minor'] ?? null) ? $final : null;
    }

    /** @param array<string, mixed> $snapshot */
    private function lineAllocationsMatch(AffiliateConversion $conversion, array $snapshot): bool
    {
        $lines = $snapshot['line_calculation']['lines'] ?? null;

        if ($lines === null) {
            return $conversion->lines()->doesntExist();
        }

        $weights = $snapshot['allocation_weights'] ?? null;
        $revenueWeights = $snapshot['revenue_allocation_weights'] ?? null;
        $index = $snapshot['allocation_index'] ?? null;
        $full = $snapshot['full_commission_minor'] ?? null;

        if (! is_array($lines) || ! array_is_list($lines) || $lines === [] || ! is_array($weights) || ! array_is_list($weights)
            || ! is_array($revenueWeights) || ! array_is_list($revenueWeights) || count($weights) !== count($revenueWeights)
            || ! is_int($index) || ! is_int($full) || ! isset($weights[$index])) {
            return false;
        }

        $basisWeights = [];
        $commissionWeights = [];
        $lineTerms = $snapshot['mode_params']['lines'] ?? null;

        foreach ($lines as $position => $line) {
            if (! is_array($line) || ! is_string($line['key'] ?? null)) {
                return false;
            }

            $basisWeights[] = ($line['is_eligible'] ?? false) ? (int) ($line['basis_minor'] ?? 0) : 0;
            $commissionWeights[] = is_array($lineTerms) ? (int) ($lineTerms[$position]['commission_minor'] ?? 0) : $basisWeights[$position];
        }

        $basisTotal = array_sum($basisWeights);
        $commissionRows = MinorApportioner::apportionWeightedTotals(array_map(static fn (mixed $weight): float => $full * (float) $weight, $weights));
        $basisRows = MinorApportioner::apportionWeightedTotals(array_map(static fn (mixed $weight): float => $basisTotal * (float) $weight, $revenueWeights));

        if (array_sum($commissionWeights) === 0 && array_sum($commissionRows) > 0) {
            foreach ($lines as $position => $line) {
                if ($line['is_eligible'] ?? false) {
                    $commissionWeights[$position] = 1;

                    break;
                }
            }
        }

        $commissionShares = MinorApportioner::apportionMatrix($commissionRows, array_values($commissionWeights))[$index];
        $basisShares = MinorApportioner::apportionMatrix($basisRows, $basisWeights)[$index];
        $stored = $conversion->lines()->get()->keyBy('order_line_key');

        if ($stored->count() !== count($lines) || $conversion->value_minor !== $basisRows[$index]) {
            return false;
        }

        foreach ($lines as $position => $line) {
            $actual = $stored->get($line['key']);

            if ($actual === null || $actual->commission_minor !== $commissionShares[$position]
                || $actual->basis_minor !== $basisShares[$position] || $actual->quantity !== (int) $line['quantity']
                || $actual->is_eligible !== (bool) $line['is_eligible']) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $params */
    private function priceFromParams(array $params): int
    {
        $type = (string) ($params['type'] ?? '');
        $value = (int) ($params['value'] ?? 0);
        $base = (int) ($params['base_amount_minor'] ?? 0);
        $scale = max(1, (int) ($params['percentage_scale'] ?? 100));

        $commission = CommissionType::tryFrom($type) === CommissionType::Fixed
            ? max(0, $value)
            : (int) max(0, round(($base * $value) / ($scale * 100)));

        return $this->clamp($commission, $params);
    }

    /** @param array<string, mixed> $params */
    private function clamp(int $amountMinor, array $params): int
    {
        if ($amountMinor === 0) {
            return 0;
        }

        $clamped = max(0, $amountMinor);
        $minimum = isset($params['minimum_minor']) && is_numeric($params['minimum_minor']) ? (int) $params['minimum_minor'] : 0;
        $maximum = isset($params['maximum_minor']) && is_numeric($params['maximum_minor']) ? (int) $params['maximum_minor'] : null;

        if ($clamped < $minimum) {
            return $minimum;
        }

        if ($maximum !== null && $clamped > $maximum) {
            return max($minimum, $maximum);
        }

        return $clamped;
    }
}

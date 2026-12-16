<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Queries;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionSchedule;
use AIArmada\Affiliates\Features\Conversions\Actions\RecordConversionDecision;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionDecisionReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionDecisionRecord;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversionDecision;
use AIArmada\Affiliates\Features\Conversions\Support\MinorApportioner;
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
            ->forOwner(includeGlobal: true)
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

        return [
            'hash_matches' => $hashMatches,
            'commission_matches' => $expected !== null && $expected === $record->commissionMinor,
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
            'schedule_lines' => $this->scheduleLinesFinal($params),
            default => null,
        };

        if ($full === null) {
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
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** @param array<string, mixed> $params */
    private function scheduleLinesFinal(array $params): ?int
    {
        $lines = $params['lines'] ?? null;

        if (! is_array($lines)) {
            return null;
        }

        $total = 0;

        foreach ($lines as $line) {
            if (! is_array($line)) {
                return null;
            }

            $commission = $line['commission_minor'] ?? null;

            if (! is_numeric($commission)) {
                return null;
            }

            $total += (int) $commission;
        }

        return $total;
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

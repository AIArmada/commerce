<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversionDecision;
use LogicException;

final readonly class RecordConversionDecision
{
    /**
     * Persist the immutable decision evidence for a freshly recorded conversion.
     *
     * @param  array<string, mixed>  $evidence
     */
    public function record(AffiliateConversion $conversion, array $evidence): void
    {
        $snapshot = $this->canonicalize($evidence);

        $decision = new AffiliateConversionDecision;
        $decision->forceFill([
            'conversion_id' => (string) $conversion->getKey(),
            'owner_type' => $conversion->owner_type,
            'owner_id' => $conversion->owner_id,
            'affiliate_id' => (string) $conversion->affiliate_id,
            'program_policy_version_id' => $conversion->program_policy_version_id,
            'customer_assignment_id' => $conversion->customer_assignment_id,
            'attribution_reason' => is_string($evidence['attribution_reason'] ?? null) ? $evidence['attribution_reason'] : null,
            'basis_minor' => (int) ($evidence['basis_minor'] ?? 0),
            'commission_minor' => (int) ($evidence['portion_commission_minor'] ?? $conversion->commission_minor),
            'currency' => (string) $conversion->commission_currency,
            'applied_rules' => $evidence['applied_rules'] ?? null,
            'excluded_rules' => $evidence['excluded_rules'] ?? null,
            'fx_evidence' => $evidence['fx_evidence'] ?? null,
            'maturity_evidence' => $evidence['maturity_evidence'] ?? null,
            'budget_evidence' => $evidence['budget_evidence'] ?? null,
            'snapshot' => $snapshot,
            'replay_hash' => self::hash($snapshot),
        ]);

        if (! $decision->save()) {
            throw new LogicException('Conversion decision record creation was cancelled.');
        }
    }

    /** @param array<string, mixed> $snapshot */
    public static function hash(array $snapshot): string
    {
        return hash('sha256', json_encode(self::canonicalize($snapshot), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::canonicalize($item), $value);
        }

        ksort($value);

        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalize($item);
        }

        return $value;
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Support;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyReader;
use Carbon\CarbonImmutable;

final readonly class ConversionPolicyGate
{
    public function __construct(private ProgramPolicyReader $policies) {}

    public function payoutBlockReason(AffiliateConversion $conversion, CarbonImmutable $at): ?string
    {
        if ($conversion->conversion_type === 'adjustment') {
            $root = AffiliateConversion::query()->withoutOwnerScope()->find($conversion->parent_conversion_id);

            if ($root === null || $root->affiliate_id !== $conversion->affiliate_id
                || $root->owner_type !== $conversion->owner_type || (string) $root->owner_id !== (string) $conversion->owner_id
                || $root->commission_currency !== $conversion->commission_currency) {
                return 'adjustment original obligation unavailable';
            }

            $conversion = $root;
        }

        if ($conversion->program_policy_version_id === null && ! isset($conversion->metadata['maturity_hold_reason'])) {
            return null;
        }

        return $this->approvalBlockReason($conversion, $at);
    }

    /**
     * Return the reason approval is blocked, or null when approval may proceed.
     * A referenced but missing policy version blocks explicitly instead of
     * silently bypassing accepted terms.
     */
    public function approvalBlockReason(AffiliateConversion $conversion, CarbonImmutable $at): ?string
    {
        $hold = $conversion->metadata['maturity_hold_reason'] ?? null;

        if (is_string($hold) && mb_trim($hold) !== '') {
            return 'maturity hold: ' . mb_trim($hold);
        }

        $versionId = $conversion->program_policy_version_id;
        $snapshot = null;

        if (is_string($versionId) && $versionId !== '') {
            $snapshot = $this->policies->snapshotById($versionId);

            if ($snapshot === null) {
                return 'accepted policy version unavailable';
            }
        }

        if ($snapshot !== null && $snapshot->qualificationEvent !== null) {
            $recordedEvent = $conversion->metadata['qualification_event'] ?? null;

            if ($recordedEvent !== $snapshot->qualificationEvent) {
                return 'required qualification event not recorded';
            }

            if ($conversion->qualified_at === null) {
                return 'qualification time not recorded';
            }

            if ($conversion->occurred_at !== null && $conversion->qualified_at->lessThan($conversion->occurred_at)) {
                return 'qualification predates conversion';
            }

            if ($conversion->qualified_at->greaterThan($at)) {
                return 'qualification is future-dated';
            }

            if ($snapshot->maturityDays !== null) {
                $maturesAt = $conversion->qualified_at->addDays($snapshot->maturityDays);

                if ($maturesAt->greaterThan($at)) {
                    return 'conversion not yet mature';
                }
            }
        }

        if ($snapshot !== null && $snapshot->qualificationEvent === null && $snapshot->maturityDays !== null
            && ($conversion->occurred_at === null || $conversion->occurred_at->addDays($snapshot->maturityDays)->greaterThan($at))) {
            return 'conversion not yet mature';
        }

        if ($conversion->mature_at !== null && $conversion->mature_at->greaterThan($at)) {
            return 'conversion not yet mature';
        }

        return null;
    }
}

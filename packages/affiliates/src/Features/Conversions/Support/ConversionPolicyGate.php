<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Support;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyReader;
use Carbon\CarbonImmutable;

final readonly class ConversionPolicyGate
{
    public function __construct(private ProgramPolicyReader $policies) {}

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

            if ($conversion->mature_at === null && $snapshot->maturityDays !== null) {
                $maturesAt = $conversion->qualified_at->addDays($snapshot->maturityDays);

                if ($maturesAt->greaterThan($at)) {
                    return 'conversion not yet mature';
                }
            }
        }

        if ($conversion->mature_at !== null && $conversion->mature_at->greaterThan($at)) {
            return 'conversion not yet mature';
        }

        return null;
    }
}

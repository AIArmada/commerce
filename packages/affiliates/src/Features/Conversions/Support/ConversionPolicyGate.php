<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Support;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicySnapshot;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;

final readonly class ConversionPolicyGate
{
    /** @param array<string, ProgramPolicySnapshot|null> $policySnapshots */
    public function __construct(
        private ?ProgramPolicyReader $policies = null,
        private array $policySnapshots = [],
    ) {}

    /**
     * @param  iterable<AffiliateConversion>  $conversions
     */
    public function withSnapshotsFor(iterable $conversions): self
    {
        $ids = [];

        foreach ($conversions as $conversion) {
            $id = $conversion->program_policy_version_id;

            if (is_string($id) && $id !== '') {
                $ids[] = $id;
            }
        }

        $ids = array_values(array_unique($ids));

        if ($ids === [] || $this->policies === null) {
            return $this;
        }

        if (method_exists($this->policies, 'snapshotsByIds')) {
            $loader = Closure::fromCallable([$this->policies, 'snapshotsByIds']);
            $loaded = $loader($ids);

            if (is_array($loaded)) {
                $snapshots = [];

                foreach ($ids as $id) {
                    $snapshot = $loaded[$id] ?? null;
                    $snapshots[$id] = $snapshot instanceof ProgramPolicySnapshot ? $snapshot : null;
                }

                return new self($this->policies, $snapshots);
            }
        }

        $snapshots = [];

        foreach ($ids as $id) {
            $snapshots[$id] = $this->policies->snapshotById($id);
        }

        return new self($this->policies, $snapshots);
    }

    public function payoutBlockReason(AffiliateConversion $conversion, CarbonImmutable $at, bool $lockRoot = false): ?string
    {
        if ($conversion->conversion_type === 'adjustment') {
            $query = AffiliateConversion::query()->withoutOwnerScope()->whereKey($conversion->parent_conversion_id);

            if ($lockRoot) {
                $query->lockForUpdate();
            }

            $root = $query->first();

            if ($root === null || $root->affiliate_id !== $conversion->affiliate_id
                || $root->owner_type !== $conversion->owner_type || (string) $root->owner_id !== (string) $conversion->owner_id
                || $root->commission_currency !== $conversion->commission_currency || $root->payer_reference !== $conversion->payer_reference
                || $root->parent_conversion_id !== null || (! $root->status->equals(ApprovedConversion::class) && ! $root->status->equals(PaidConversion::class))) {
                return 'adjustment original obligation unavailable';
            }

            $conversion = $root;
        }

        if ($conversion->program_policy_version_id === null && ! isset($conversion->metadata['maturity_hold_reason'])) {
            return null;
        }

        $owner = OwnerContext::fromTypeAndId($conversion->owner_type, $conversion->owner_id);

        return OwnerContext::withOwner($owner, fn (): ?string => $this->approvalBlockReason($conversion, $at, $lockRoot));
    }

    /**
     * Return the reason approval is blocked, or null when approval may proceed.
     * A referenced but missing policy version blocks explicitly instead of
     * silently bypassing accepted terms.
     */
    public function approvalBlockReason(AffiliateConversion $conversion, CarbonImmutable $at, bool $lockRoot = false): ?string
    {
        if ($conversion->channel === 'upline' && $conversion->program_policy_version_id !== null) {
            $baseId = $conversion->metadata['base_conversion'] ?? null;
            $base = null;

            if (is_string($baseId) && Str::isUuid($baseId)) {
                $query = AffiliateConversion::query()->forOwner(includeGlobal: false)->whereKey($baseId);

                if ($lockRoot) {
                    $query->lockForUpdate();
                }

                $base = $query->first();
            }

            if ($base === null || $base->channel === 'upline' || $base->parent_conversion_id !== null
                || $base->program_policy_version_id !== $conversion->program_policy_version_id
                || $base->affiliate_program_id !== $conversion->affiliate_program_id
                || $base->payer_reference !== $conversion->payer_reference || $base->commission_currency !== $conversion->commission_currency
                || $base->owner_type !== $conversion->owner_type || (string) $base->owner_id !== (string) $conversion->owner_id
                || (! $base->status->equals(ApprovedConversion::class) && ! $base->status->equals(PaidConversion::class))) {
                return 'upline original obligation not approved';
            }

            $baseBlock = $this->approvalBlockReason($base, $at, $lockRoot);

            if ($baseBlock !== null) {
                return $baseBlock;
            }
        }

        $hold = $conversion->metadata['maturity_hold_reason'] ?? null;

        if (is_string($hold) && mb_trim($hold) !== '') {
            return 'maturity hold: ' . mb_trim($hold);
        }

        $versionId = $conversion->program_policy_version_id;
        $snapshot = null;

        if (is_string($versionId) && $versionId !== '') {
            $snapshot = array_key_exists($versionId, $this->policySnapshots)
                ? $this->policySnapshots[$versionId]
                : $this->policies?->snapshotById($versionId);

            if ($snapshot === null || $snapshot->programId !== $conversion->affiliate_program_id || $snapshot->publishedAt === null) {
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

        if ($snapshot !== null && $snapshot->qualificationEvent === null && $snapshot->maturityDays === null && $conversion->mature_at === null) {
            return 'conversion maturity time unavailable';
        }

        if ($conversion->mature_at !== null && $conversion->mature_at->greaterThan($at)) {
            return 'conversion not yet mature';
        }

        return null;
    }
}

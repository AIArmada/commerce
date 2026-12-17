<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Actions;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRatePolicyReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliatePolicyAcceptance;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramParticipationGrant;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramPolicyVersion;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use LogicException;

final readonly class AdministerProgramPolicy implements ProgramPolicyAdministration
{
    /** @param array<string, mixed> $terms */
    public function createDraft(string $programId, array $terms): string
    {
        $connection = (new AffiliateProgramPolicyVersion)->getConnection();

        return $connection->transaction(function () use ($programId, $terms): string {
            $program = AffiliateProgram::query()->lockForUpdate()->findOrFail($programId);

            $commissionType = $terms['commission_type'] ?? $program->commission_type->value;
            $commissionValue = $terms['commission_value'] ?? $program->default_commission_rate_basis_points;

            if (! is_string($commissionType) || ! is_int($commissionValue) || $commissionValue < 0) {
                throw new LogicException('Program policy commission terms must be a valid type and non-negative value.');
            }

            CommissionType::from($commissionType);
            $this->assertValidTerms($terms);

            $nextNumber = (int) AffiliateProgramPolicyVersion::query()
                ->where('program_id', $program->getKey())
                ->max('version_number') + 1;

            $version = new AffiliateProgramPolicyVersion;
            $version->forceFill([
                'program_id' => (string) $program->getKey(),
                'version_number' => $nextNumber,
                'status' => 'draft',
                'commission_type' => $commissionType,
                'commission_value' => $commissionValue,
                'cookie_lifetime_days' => isset($terms['cookie_lifetime_days']) ? (int) $terms['cookie_lifetime_days'] : null,
                'maturity_days' => isset($terms['maturity_days']) ? (int) $terms['maturity_days'] : null,
                'qualification_event' => isset($terms['qualification_event']) && is_string($terms['qualification_event']) ? $terms['qualification_event'] : null,
                'terms_snapshot' => $terms,
                'effective_from' => isset($terms['effective_from']) ? CarbonImmutable::parse((string) $terms['effective_from']) : null,
            ]);

            if (! $version->save()) {
                throw new LogicException('Program policy draft creation was cancelled.');
            }

            return (string) $version->getKey();
        }, attempts: 3);
    }

    public function activate(string $policyVersionId, ?CarbonImmutable $effectiveFrom = null): void
    {
        $connection = (new AffiliateProgramPolicyVersion)->getConnection();

        $connection->transaction(function () use ($policyVersionId, $effectiveFrom): void {
            $probe = AffiliateProgramPolicyVersion::query()
                ->whereKey($policyVersionId)
                ->firstOrFail();

            $program = AffiliateProgram::query()
                ->whereKey($probe->program_id)
                ->lockForUpdate()
                ->firstOrFail();

            $version = AffiliateProgramPolicyVersion::query()
                ->whereKey($policyVersionId)
                ->where('program_id', $program->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($version->status !== 'draft') {
                throw new LogicException('Only draft program policy versions can be activated.');
            }

            $from = $effectiveFrom ?? $version->effective_from ?? CarbonImmutable::now();

            $latestFrom = AffiliateProgramPolicyVersion::query()
                ->where('program_id', $version->program_id)
                ->whereKeyNot((string) $version->getKey())
                ->whereIn('status', ['active', 'superseded'])
                ->whereNotNull('effective_from')
                ->max('effective_from');

            if ($latestFrom !== null && ! $from->greaterThan(CarbonImmutable::parse((string) $latestFrom))) {
                throw new LogicException('Policy activation effective time must be after the latest existing version to avoid inverted ranges.');
            }

            $open = AffiliateProgramPolicyVersion::query()
                ->where('program_id', $version->program_id)
                ->where('status', 'active')
                ->whereKeyNot((string) $version->getKey())
                ->where(function ($query): void {
                    $query->whereNull('effective_until');
                })
                ->lockForUpdate()
                ->get();

            foreach ($open as $previous) {
                $previous->forceFill([
                    'status' => 'superseded',
                    'effective_until' => $from,
                ])->save();
            }

            $terms = $version->terms_snapshot ?? [];
            $terms['rate_policy'] = app(CommissionRatePolicyReader::class)
                ->ratePolicyForProgram((string) $program->getKey(), $from);

            $version->forceFill([
                'status' => 'active',
                'effective_from' => $from,
                'effective_until' => null,
                'published_at' => $version->published_at ?? CarbonImmutable::now(),
                'terms_snapshot' => $terms,
            ])->save();
        }, attempts: 3);
    }

    public function accept(string $programId, string $policyVersionId, string $affiliateId, string $actorId, ?string $source = null): void
    {
        if ($actorId !== $affiliateId) {
            throw new LogicException('Program policy acceptance must be recorded by the accepting affiliate itself.');
        }

        $connection = (new AffiliatePolicyAcceptance)->getConnection();

        $connection->transaction(function () use ($programId, $policyVersionId, $affiliateId, $actorId, $source): void {
            $program = AffiliateProgram::query()->withoutGlobalScopes()->whereKey($programId)->firstOrFail();
            $identity = app(AffiliateLifecycleReader::class)->findById($affiliateId);

            if ($identity === null) {
                throw new AuthorizationException('Program policy acceptance requires a verified affiliate identity.');
            }

            if (OwnerContext::hasOverride()) {
                $caller = OwnerContext::resolve();
                $callerType = $caller?->getMorphClass();
                $callerId = $caller === null ? null : (string) $caller->getKey();
                $matchesProgramOwner = $callerType === $program->owner_type && $callerId === ($program->owner_id === null ? null : (string) $program->owner_id);
                $matchesAffiliateOwner = $callerType === $identity->reference->ownerType && $callerId === ($identity->reference->ownerId === null ? null : (string) $identity->reference->ownerId);

                if (! $matchesProgramOwner && ! $matchesAffiliateOwner) {
                    throw new AuthorizationException('Program policy acceptance requires the program owner or the accepting affiliate as caller.');
                }
            }

            $programOwner = OwnerContext::fromTypeAndId($program->owner_type, $program->owner_id);
            $affiliateOwner = OwnerContext::fromTypeAndId($identity->reference->ownerType, $identity->reference->ownerId);

            $version = OwnerContext::withOwner($programOwner, fn (): AffiliateProgramPolicyVersion => AffiliateProgramPolicyVersion::query()
                ->whereKey($policyVersionId)
                ->where('program_id', $programId)
                ->lockForUpdate()
                ->firstOrFail());

            $now = CarbonImmutable::now();

            if (! in_array($version->status, ['active', 'superseded'], true)
                || ($version->effective_until !== null && $version->effective_until->lessThanOrEqualTo($now))) {
                throw new LogicException('Program policy acceptance requires published terms that have not expired.');
            }

            $membership = OwnerContext::withOwner(
                $affiliateOwner,
                fn () => app(ProgramMembershipReader::class)->find($affiliateId, $programId),
            );

            if ($membership === null || ! $membership->active) {
                throw new LogicException('Program policy acceptance requires an active program membership.');
            }

            $delegated = ($program->owner_type !== $identity->reference->ownerType)
                || (($program->owner_id === null ? null : (string) $program->owner_id) !== ($identity->reference->ownerId === null ? null : (string) $identity->reference->ownerId));

            if ($delegated) {
                $grant = AffiliateProgramParticipationGrant::query()
                    ->withoutGlobalScopes()
                    ->where('program_id', $programId)
                    ->where('affiliate_id', $affiliateId)
                    ->where('program_owner_type', $program->owner_type)
                    ->where('program_owner_id', $program->owner_id)
                    ->where('affiliate_owner_type', $identity->reference->ownerType)
                    ->where('affiliate_owner_id', $identity->reference->ownerId)
                    ->whereNull('revoked_at')
                    ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', CarbonImmutable::now()))
                    ->first();

                if ($grant === null) {
                    throw new AuthorizationException('Delegated program policy acceptance requires an issued participation grant.');
                }

                $membershipModel = OwnerContext::withOwner($affiliateOwner, fn (): ?AffiliateProgramMembership => AffiliateProgramMembership::query()
                    ->where('program_id', $programId)
                    ->where('affiliate_id', $affiliateId)
                    ->first());

                if ($membershipModel === null || $membershipModel->participation_grant_id !== $grant->id) {
                    throw new AuthorizationException('Delegated program policy acceptance requires a membership originating from the issued grant.');
                }
            }

            $existing = OwnerContext::withOwner($programOwner, fn () => AffiliatePolicyAcceptance::query()
                ->where('policy_version_id', $policyVersionId)
                ->where('affiliate_id', $affiliateId)
                ->first());

            if ($existing !== null) {
                return;
            }

            $acceptance = new AffiliatePolicyAcceptance;
            $acceptance->forceFill([
                'program_id' => $programId,
                'policy_version_id' => $policyVersionId,
                'affiliate_id' => $affiliateId,
                'accepted_by_type' => 'affiliate',
                'accepted_by_id' => $actorId,
                'accepted_at' => CarbonImmutable::now(),
                'acceptance_source' => $source,
            ]);

            try {
                OwnerContext::withOwner($programOwner, function () use ($acceptance): void {
                    $acceptance->getConnection()->transaction(function () use ($acceptance): void {
                        if (! $acceptance->save()) {
                            throw new LogicException('Program policy acceptance was cancelled.');
                        }
                    }, attempts: 1);
                });
            } catch (QueryException $exception) {
                if ((string) ($exception->errorInfo[0] ?? $exception->getCode()) !== '23505') {
                    throw $exception;
                }
            }
        }, attempts: 3);
    }

    /** @param array<string, mixed> $terms */
    private function assertValidTerms(array $terms): void
    {
        $allowedTopLevel = [
            'commission_type', 'commission_value', 'cookie_lifetime_days', 'maturity_days',
            'qualification_event', 'require_acceptance', 'line_pricing', 'budgets', 'effective_from',
        ];

        foreach (array_keys($terms) as $key) {
            if (! in_array($key, $allowedTopLevel, true)) {
                throw new InvalidArgumentException("Unknown program policy term [{$key}].");
            }
        }

        foreach (['cookie_lifetime_days', 'maturity_days'] as $dayKey) {
            if (array_key_exists($dayKey, $terms) && $terms[$dayKey] !== null
                && (! is_int($terms[$dayKey]) || $terms[$dayKey] < 0)) {
                throw new InvalidArgumentException("Program policy term [{$dayKey}] must be a non-negative integer or null.");
            }
        }

        if (array_key_exists('qualification_event', $terms) && $terms['qualification_event'] !== null
            && (! is_string($terms['qualification_event']) || mb_trim($terms['qualification_event']) === '')) {
            throw new InvalidArgumentException('Program policy term [qualification_event] must be a non-empty string or null.');
        }

        if (array_key_exists('require_acceptance', $terms) && ! is_bool($terms['require_acceptance'])) {
            throw new InvalidArgumentException('Program policy term [require_acceptance] must be boolean.');
        }

        if (array_key_exists('line_pricing', $terms)) {
            $this->assertValidLinePricing($terms['line_pricing']);
        }

        if (array_key_exists('budgets', $terms)) {
            $this->assertValidBudgets($terms['budgets']);
        }
    }

    private function assertValidLinePricing(mixed $linePricing): void
    {
        if (! is_array($linePricing)) {
            throw new InvalidArgumentException('Program policy term [line_pricing] must be an array.');
        }

        $allowed = ['include_discount', 'include_tax', 'include_shipping', 'basis_source', 'eligible', 'excluded'];

        foreach (array_keys($linePricing) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw new InvalidArgumentException("Unknown line_pricing term [{$key}].");
            }
        }

        foreach (['include_discount', 'include_tax', 'include_shipping'] as $flag) {
            if (array_key_exists($flag, $linePricing) && ! is_bool($linePricing[$flag])) {
                throw new InvalidArgumentException("Line pricing term [{$flag}] must be boolean.");
            }
        }

        if (array_key_exists('basis_source', $linePricing)
            && ! in_array($linePricing['basis_source'], ['components', 'net_revenue'], true)) {
            throw new InvalidArgumentException('Line pricing term [basis_source] must be components or net_revenue.');
        }

        foreach (['eligible', 'excluded'] as $ruleSet) {
            if (! array_key_exists($ruleSet, $linePricing)) {
                continue;
            }

            $set = $linePricing[$ruleSet];

            if (! is_array($set)) {
                throw new InvalidArgumentException("Line pricing term [{$ruleSet}] must be an array.");
            }

            foreach (array_keys($set) as $key) {
                if (! in_array($key, ['skus', 'purchasables', 'categories'], true)) {
                    throw new InvalidArgumentException("Unknown line pricing rule set term [{$ruleSet}.{$key}].");
                }

                $values = $set[$key];

                if (! is_array($values)) {
                    throw new InvalidArgumentException("Line pricing rule set [{$ruleSet}.{$key}] must be a list of strings.");
                }

                foreach ($values as $value) {
                    if (! is_string($value) || $value === '') {
                        throw new InvalidArgumentException("Line pricing rule set [{$ruleSet}.{$key}] must be a list of non-empty strings.");
                    }
                }
            }
        }
    }

    private function assertValidBudgets(mixed $budgets): void
    {
        if (! is_array($budgets)) {
            throw new InvalidArgumentException('Program policy term [budgets] must be an array.');
        }

        $allowed = ['currency', 'period', 'program_minor', 'member_minor', 'program_count', 'member_count', 'campaigns', 'campaign_counts'];

        foreach (array_keys($budgets) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw new InvalidArgumentException("Unknown budgets term [{$key}].");
            }
        }

        if (isset($budgets['currency']) && (! is_string($budgets['currency']) || mb_strlen($budgets['currency']) !== 3)) {
            throw new InvalidArgumentException('Budgets term [currency] must be a three-letter currency code.');
        }

        if (isset($budgets['period']) && ! in_array($budgets['period'], ['daily', 'monthly', 'annual', 'lifetime'], true)) {
            throw new InvalidArgumentException('Budgets term [period] must be daily, monthly, annual or lifetime.');
        }

        foreach (['program_count', 'member_count'] as $countCeiling) {
            if (array_key_exists($countCeiling, $budgets) && $budgets[$countCeiling] !== null
                && (! is_int($budgets[$countCeiling]) || $budgets[$countCeiling] < 0)) {
                throw new InvalidArgumentException("Budgets term [{$countCeiling}] must be a non-negative integer or null.");
            }
        }

        if (isset($budgets['campaign_counts'])) {
            if (! is_array($budgets['campaign_counts'])) {
                throw new InvalidArgumentException('Budgets term [campaign_counts] must be a map of campaign keys to count ceilings.');
            }

            foreach ($budgets['campaign_counts'] as $campaign => $ceiling) {
                if (! is_string($campaign) || $campaign === ''
                    || ($ceiling !== null && (! is_int($ceiling) || $ceiling < 0))) {
                    throw new InvalidArgumentException('Budgets campaign_counts must map non-empty keys to non-negative integer ceilings or null.');
                }
            }
        }

        foreach (['program_minor', 'member_minor'] as $ceiling) {
            if (array_key_exists($ceiling, $budgets) && $budgets[$ceiling] !== null
                && (! is_int($budgets[$ceiling]) || $budgets[$ceiling] < 0)) {
                throw new InvalidArgumentException("Budgets term [{$ceiling}] must be a non-negative integer or null.");
            }
        }

        if (isset($budgets['campaigns'])) {
            if (! is_array($budgets['campaigns'])) {
                throw new InvalidArgumentException('Budgets term [campaigns] must be a map of campaign keys to ceilings.');
            }

            foreach ($budgets['campaigns'] as $campaign => $ceiling) {
                if (! is_string($campaign) || $campaign === ''
                    || ($ceiling !== null && (! is_int($ceiling) || $ceiling < 0))) {
                    throw new InvalidArgumentException('Budgets campaigns must map non-empty keys to non-negative integer ceilings or null.');
                }
            }
        }
    }
}

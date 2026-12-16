<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Actions;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliatePolicyAcceptance;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramPolicyVersion;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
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

            $nextNumber = (int) AffiliateProgramPolicyVersion::query()
                ->withoutGlobalScope('program_owner')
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
            $version = AffiliateProgramPolicyVersion::query()
                ->whereKey($policyVersionId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($version->status !== 'draft') {
                throw new LogicException('Only draft program policy versions can be activated.');
            }

            $from = $effectiveFrom ?? $version->effective_from ?? CarbonImmutable::now();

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

            $version->forceFill([
                'status' => 'active',
                'effective_from' => $from,
                'effective_until' => null,
                'published_at' => $version->published_at ?? CarbonImmutable::now(),
            ])->save();
        }, attempts: 3);
    }

    public function accept(string $programId, string $policyVersionId, string $affiliateId, ?string $source = null): void
    {
        $connection = (new AffiliatePolicyAcceptance)->getConnection();

        $connection->transaction(function () use ($programId, $policyVersionId, $affiliateId, $source): void {
            $version = AffiliateProgramPolicyVersion::query()
                ->whereKey($policyVersionId)
                ->where('program_id', $programId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($version->status !== 'active') {
                throw new LogicException('Program policy acceptances require an active policy version.');
            }

            $existing = AffiliatePolicyAcceptance::query()
                ->where('policy_version_id', $policyVersionId)
                ->where('affiliate_id', $affiliateId)
                ->first();

            if ($existing !== null) {
                return;
            }

            $acceptance = new AffiliatePolicyAcceptance;
            $acceptance->forceFill([
                'program_id' => $programId,
                'policy_version_id' => $policyVersionId,
                'affiliate_id' => $affiliateId,
                'accepted_at' => CarbonImmutable::now(),
                'acceptance_source' => $source,
            ]);

            try {
                if (! $acceptance->save()) {
                    throw new LogicException('Program policy acceptance was cancelled.');
                }
            } catch (QueryException $exception) {
                if ((string) ($exception->errorInfo[0] ?? $exception->getCode()) !== '23505') {
                    throw $exception;
                }
            }
        }, attempts: 3);
    }
}

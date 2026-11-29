<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Queries;

use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardSourceFact;
use AIArmada\Rewards\Data\RewardVerificationLevel;
use AIArmada\Rewards\Features\Programs\Api\RewardPolicySnapshot;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramSnapshot;
use AIArmada\Rewards\Queries\RewardModerationPolicyQuery;
use Carbon\CarbonImmutable;

/**
 * Automation candidate resolution for single-fact evaluation.
 *
 * For one committed source fact, resolves every (active program, enabled
 * component, bound role, recipient) tuple the evaluate job must attempt.
 * Binding follows the kernel exactly: sharer-side roles bind the fact's
 * sharer id, actor-side roles bind the fact's actor id. Invalid and
 * cancelled facts yield no candidates — automation stays silent instead
 * of freezing rejection rows for facts that could never qualify;
 * policy-merit rejections still freeze through explicit calls.
 * Unattributed facts drop only the sharer side: sharer-bound roles need
 * attributed evidence, while actor-bound roles may earn the actor's own
 * unattributed act.
 */
final class RewardEvaluationCandidates
{
    /**
     * @param  bool  $systemEnumeration  System context (queued job): widen the
     *                                   program scan past the ambient owner scope — every candidate is then
     *                                   evaluated under its own program owner by the caller.
     * @return list<array{
     *     program: RewardProgramSnapshot,
     *     version: RewardPolicySnapshot,
     *     components: list<RewardComponent>,
     *     milestones: list<array<string, mixed>>,
     *     role: RewardBeneficiaryRole,
     *     recipient_id: string,
     * }>
     */
    public static function for(RewardSourceFact $fact, CarbonImmutable $at, bool $systemEnumeration = false): array
    {
        if (! $fact->isValid || $fact->isCancelled) {
            return [];
        }

        $sides = [];

        if ($fact->sharerId !== null && $fact->isAttributed) {
            $sides[] = ['role' => RewardBeneficiaryRole::Sharer, 'recipient_id' => $fact->sharerId];
        }

        if ($fact->actorId !== null) {
            $sides[] = [
                'role' => RewardBeneficiaryRole::actorSide($fact->actorRole),
                'recipient_id' => $fact->actorId,
            ];
        }

        if ($sides === []) {
            return [];
        }

        $at = $at->setTimezone('UTC');
        $candidates = [];

        foreach (app(RewardProgramLockApi::class)->activePolicies($at->toIso8601String(), $systemEnumeration) as $entry) {
            $program = $entry['program'];
            $resolved = $entry['policy'];

            $rules = $resolved->rules;
            $entries = is_array($rules['components'] ?? null) ? $rules['components'] : [];

            foreach ($sides as $side) {
                $components = [];

                foreach ($entries as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }

                    $component = RewardComponent::tryFrom((string) ($entry['type'] ?? ''));

                    if (! $component instanceof RewardComponent) {
                        continue;
                    }

                    $variants = $entry['variants'] ?? null;

                    if (is_array($variants)) {
                        $matches = false;

                        foreach ($variants as $variant) {
                            if (is_array($variant)
                                && in_array($fact->outcome, $variant['outcomes'] ?? [], true)
                                && in_array($side['role']->value, $variant['roles'] ?? [], true)) {
                                $matches = true;

                                break;
                            }
                        }

                        if ($matches) {
                            $components[$component->value] = $component;
                        }

                        continue;
                    }

                    if (in_array($fact->outcome, $rules['eligibility']['outcomes'] ?? [], true)) {
                        $components[$component->value] = $component;
                    }
                }

                $milestones = [];

                $eligibility = is_array($rules['eligibility'] ?? null) ? $rules['eligibility'] : [];
                $eligibilityOutcomes = is_array($eligibility['outcomes'] ?? null) ? $eligibility['outcomes'] : [];

                foreach (is_array($rules['milestones'] ?? null) ? $rules['milestones'] : [] as $milestone) {
                    if (! is_array($milestone)) {
                        continue;
                    }

                    $outcomes = is_array($milestone['outcomes'] ?? null) ? $milestone['outcomes'] : $eligibilityOutcomes;

                    if (($eligibilityOutcomes !== [] && ! in_array($fact->outcome, $eligibilityOutcomes, true))
                        || ($outcomes !== [] && ! in_array($fact->outcome, $outcomes, true))) {
                        continue;
                    }

                    $roles = is_array($milestone['roles'] ?? null) ? $milestone['roles'] : [];

                    if ($roles !== [] && ! in_array($side['role']->value, $roles, true)) {
                        continue;
                    }

                    $minimum = RewardVerificationLevel::tryFrom((string) ($milestone['min_verification'] ?? $eligibility['min_verification'] ?? ''));

                    if ($minimum instanceof RewardVerificationLevel
                        && ! $fact->verification->satisfiesFor($minimum, $fact->outcome, RewardModerationPolicyQuery::outcomes())) {
                        continue;
                    }

                    if (($milestone['first_only'] ?? false) === true && ! $fact->isFirstTime) {
                        continue;
                    }

                    $milestones[] = $milestone;
                }

                if ($components === [] && $milestones === []) {
                    continue;
                }

                $candidates[] = [
                    'program' => $program,
                    'version' => $resolved,
                    'components' => array_values($components),
                    'milestones' => $milestones,
                    'role' => $side['role'],
                    'recipient_id' => $side['recipient_id'],
                ];
            }
        }

        return $candidates;
    }
}

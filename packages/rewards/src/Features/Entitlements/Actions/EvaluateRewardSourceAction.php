<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Actions;

use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardSourceFact;
use AIArmada\Rewards\Features\Enrollment\Api\RewardEnrollmentConsentApi;
use AIArmada\Rewards\Features\Entitlements\Queries\RewardEvaluationCandidates;
use AIArmada\Rewards\Features\Entitlements\Support\RewardSourceJobScope;
use AIArmada\Rewards\Features\Programs\Api\RewardPolicySnapshot;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramSnapshot;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class EvaluateRewardSourceAction
{
    public function __construct(
        private RewardProgramLockApi $programs,
        private RewardEnrollmentConsentApi $enrollmentConsent,
        private RewardGratitudePlanner $gratitudePlanner,
        private string $businessKey,
        private ?string $onlyRecipientId = null,
        private ?RewardBeneficiaryRole $onlyRole = null,
        private ?string $onlyRecipientType = null,
        private ?string $onlyFamilyKey = null,
        private bool $systemEnumeration = false,
    ) {}

    public function handle(RewardSourceFactReader $reader, EvaluateRewardEntitlementAction $evaluate): void
    {
        RewardSourceJobScope::assertScope($this->systemEnumeration);

        $fact = $reader->read($this->businessKey);

        if (! $fact instanceof RewardSourceFact) {
            return;
        }

        $now = CarbonImmutable::now('UTC');
        $recipientType = $this->onlyRecipientType ?? $this->recipientType();

        foreach (RewardEvaluationCandidates::for($fact, $now, systemEnumeration: $this->systemEnumeration) as $candidate) {
            if (! $this->inScope($candidate)) {
                continue;
            }

            try {
                $this->programs->withProgramOwner($candidate['program']->id, function () use ($evaluate, $fact, $candidate, $now, $recipientType, $reader): void {
                    foreach ($candidate['components'] as $component) {
                        try {
                            $evaluate->handle(
                                $candidate['program']->id,
                                $component,
                                $recipientType,
                                $candidate['recipient_id'],
                                $candidate['role'],
                                $this->businessKey,
                                $now,
                                'system',
                                null,
                                'system',
                            );
                        } catch (InvalidArgumentException $exception) {
                            if (! str_starts_with($exception->getMessage(), 'Refused:')) {
                                throw $exception;
                            }
                        }
                    }

                    $this->recordMilestones($fact, $candidate['milestones'], $candidate['recipient_id'], $candidate['role']->value, $candidate['program']->id, $candidate['program']->familyKey, $recipientType, $reader);
                });
            } catch (InvalidArgumentException $exception) {
                if (str_starts_with($exception->getMessage(), 'Refused:')) {
                    continue;
                }

                throw $exception;
            }
        }
    }

    /**
     * @param  array{program: RewardProgramSnapshot, version: RewardPolicySnapshot, components: list<RewardComponent>, milestones: list<array<string, mixed>>, role: RewardBeneficiaryRole, recipient_id: string}  $candidate
     */
    private function inScope(array $candidate): bool
    {
        return ($this->onlyRecipientId === null || $candidate['recipient_id'] === $this->onlyRecipientId)
            && ($this->onlyRole === null || $candidate['role'] === $this->onlyRole)
            && ($this->onlyFamilyKey === null || $candidate['program']->familyKey === $this->onlyFamilyKey);
    }

    private function recipientType(): string
    {
        $types = config('rewards.recipient_types', []);

        if (! is_array($types) || ! is_string($types[0] ?? null) || $types[0] === '') {
            throw new InvalidArgumentException('Refused: rewards.recipient_types registers no recipient type.');
        }

        return $types[0];
    }

    /**
     * @param  list<array<string, mixed>>  $milestones
     */
    private function recordMilestones(
        RewardSourceFact $fact,
        array $milestones,
        string $recipientId,
        string $role,
        string $programId,
        string $familyKey,
        string $recipientType,
        RewardSourceFactReader $reader,
    ): void {
        $milestoneAction = new RecordRewardMilestoneContributionAction($reader, $this->programs, $this->enrollmentConsent, $this->gratitudePlanner);

        foreach ($milestones as $definition) {
            if (! is_array($definition)) {
                continue;
            }

            $component = RewardComponent::tryFrom((string) ($definition['reward']['type'] ?? ''));
            $key = $definition['key'] ?? null;
            $target = $definition['target_count'] ?? null;
            $window = $definition['window_days'] ?? null;

            if (! $component instanceof RewardComponent || ! is_string($key) || ! is_int($target) || ! is_int($window)) {
                continue;
            }

            try {
                $milestoneAction->handle(
                    $recipientType,
                    $recipientId,
                    $familyKey,
                    $key,
                    $target,
                    $window,
                    $component,
                    is_array($definition['reward']) ? $definition['reward'] : [],
                    $this->businessKey,
                    $recipientType,
                    $recipientId,
                    $role,
                    $fact->outcome,
                    $fact->occurredAt,
                    $programId,
                    $fact->snapshot(),
                );
            } catch (InvalidArgumentException $exception) {
                if (str_starts_with($exception->getMessage(), 'Refused:')) {
                    continue;
                }

                throw $exception;
            }
        }
    }
}

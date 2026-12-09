<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs;

use AIArmada\CommerceSupport\Contracts\OwnerScopedJob;
use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Features\Enrollment\Api\RewardEnrollmentConsentApi;
use AIArmada\Rewards\Features\Entitlements\Actions\EvaluateRewardEntitlementAction;
use AIArmada\Rewards\Features\Entitlements\Actions\EvaluateRewardSourceAction;
use AIArmada\Rewards\Features\Entitlements\Support\RewardSourceJobScope;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class EvaluateRewardEntitlementJob implements OwnerScopedJob, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    private readonly OwnerJobContext $context;

    public function __construct(
        public readonly string $businessKey,
        public readonly ?string $onlyRecipientId = null,
        public readonly ?RewardBeneficiaryRole $onlyRole = null,
        public readonly ?string $onlyRecipientType = null,
        public readonly ?string $onlyFamilyKey = null,
        public readonly bool $systemEnumeration = false,
    ) {
        $this->context = RewardSourceJobScope::capture($this->systemEnumeration);
    }

    public function ownerContext(): OwnerJobContext
    {
        return $this->context;
    }

    public function uniqueId(): string
    {
        return 'reward-eval:' . $this->businessKey . $this->scopeSuffix() . ':' . RewardSourceJobScope::key($this->context, $this->systemEnumeration);
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(RewardSourceFactReader $reader, EvaluateRewardEntitlementAction $evaluate, RewardProgramLockApi $programs, RewardEnrollmentConsentApi $enrollmentConsent, RewardGratitudePlanner $gratitudePlanner): void
    {
        RewardSourceJobScope::run($this->context, function () use ($reader, $evaluate, $programs, $enrollmentConsent, $gratitudePlanner): void {
            (new EvaluateRewardSourceAction(
                $programs,
                $enrollmentConsent,
                $gratitudePlanner,
                $this->businessKey,
                $this->onlyRecipientId,
                $this->onlyRole,
                $this->onlyRecipientType,
                $this->onlyFamilyKey,
                $this->systemEnumeration,
            ))->handle($reader, $evaluate);
        });
    }

    private function scopeSuffix(): string
    {
        if ($this->onlyRecipientId === null && $this->onlyRole === null && $this->onlyRecipientType === null && $this->onlyFamilyKey === null) {
            return '';
        }

        return ':' . implode('|', [
            $this->onlyRecipientType ?? '',
            $this->onlyRecipientId ?? '',
            $this->onlyRole->value ?? '',
            $this->onlyFamilyKey ?? '',
        ]);
    }
}

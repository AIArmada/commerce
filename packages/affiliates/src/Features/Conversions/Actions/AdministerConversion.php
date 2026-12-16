<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Enums\ConversionStatus as Status;
use AIArmada\Affiliates\Features\Conversions\Api\BudgetCommitmentGuard;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use AIArmada\Affiliates\Features\Conversions\Support\ConversionPolicyGate;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;

final readonly class AdministerConversion implements ConversionAdministration
{
    public function __construct(
        private ApplyConversionAccounting $accounting,
        private ReverseAffiliateConversion $reverser,
        private VoidAffiliateConversion $voider,
    ) {}

    public function transition(string $conversionId, string $status): bool
    {
        $status = Status::from($status);

        return (new AffiliateConversion)->getConnection()->transaction(function () use ($conversionId, $status): bool {
            $conversion = $this->lockConversion($conversionId);
            $target = ConversionStatus::resolveStateClassFor($status->value, $conversion);

            if ($conversion->status->equals($target)) {
                return true;
            }

            if ($status === Status::Rejected && ($conversion->conversion_type === 'external'
                || ($conversion->program_policy_version_id !== null && $conversion->channel !== 'upline'
                    && $conversion->status->canTransitionTo($target)))) {
                $this->voider->handle($conversion, 'Administrative rejection');

                return true;
            }

            if ($status === Status::Reversed) {
                $this->reverser->handle($conversion, 'Administrative reversal');

                return true;
            }

            if (in_array($status, [Status::Rejected, Status::Paid], true)) {
                $conversion->assertNotReservedByOpenPayout();
            }

            if (in_array($status, [Status::Approved, Status::Paid], true)) {
                $blockReason = app(ConversionPolicyGate::class)->approvalBlockReason($conversion, CarbonImmutable::now(), lockRoot: true);

                if ($blockReason !== null) {
                    throw new LogicException('Conversion approval blocked by accepted policy: ' . $blockReason);
                }
            }

            $previous = $conversion->status;

            if ($status === Status::Approved) {
                $conversion->approved_at = $conversion->approved_at ?? CarbonImmutable::now();
                $conversion->rejected_at = null;
                $conversion->reversed_at = null;
                $conversion->paid_at = null;
            } elseif ($status === Status::Paid) {
                $conversion->approved_at = $conversion->approved_at ?? CarbonImmutable::now();
                $conversion->paid_at = $conversion->paid_at ?? CarbonImmutable::now();
                $conversion->rejected_at = null;
                $conversion->reversed_at = null;
            } elseif ($status === Status::Rejected) {
                $conversion->rejected_at = $conversion->rejected_at ?? CarbonImmutable::now();
                $conversion->reversed_at = null;
                $conversion->paid_at = null;
            } else {
                $conversion->approved_at = null;
                $conversion->rejected_at = null;
                $conversion->reversed_at = null;
                $conversion->paid_at = null;
            }

            $conversion->status->transitionTo($target);

            if (! $conversion->refresh()->status->equals($target)) {
                throw new LogicException('Conversion status transition was cancelled.');
            }

            $this->accounting->handle($conversion, $previous);

            if ($status === Status::Rejected) {
                app(BudgetCommitmentGuard::class)->releaseForConversion((string) $conversion->getKey());
            }

            return true;
        }, attempts: 3);
    }

    public function reverse(string $conversionId, string $reason): void
    {
        (new AffiliateConversion)->getConnection()->transaction(function () use ($conversionId, $reason): void {
            $this->reverser->handle($this->lockConversion($conversionId), $reason);
        }, attempts: 3);
    }

    public function voidConversion(string $conversionId, string $reason): void
    {
        (new AffiliateConversion)->getConnection()->transaction(function () use ($conversionId, $reason): void {
            $this->voider->handle($this->lockConversion($conversionId), $reason);
        }, attempts: 3);
    }

    private function lockConversion(string $conversionId): AffiliateConversion
    {
        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            OwnerWriteGuard::findOrFailForOwner(AffiliateConversion::class, $conversionId);
        }

        $conversion = AffiliateConversion::query()->lockForUpdate()->findOrFail($conversionId);

        if ($conversion->conversion_type === 'adjustment') {
            throw new InvalidArgumentException('Manage adjustment status through its original conversion.');
        }

        return $conversion;
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Enums;

enum RewardPayoutRequestStatus: string
{
    case Requested = 'requested';
    case Approved = 'approved';
    case Submitting = 'submitting';
    case Submitted = 'submitted';
    case Confirming = 'confirming';
    case Confirmed = 'confirmed';
    case Cancelling = 'cancelling';
    case CancelConfirmed = 'cancel_confirmed';
    case Reconciling = 'reconciling';
    case Failed = 'failed';
    case Unknown = 'unknown';
    case Cancelled = 'cancelled';

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Requested => [self::Approved, self::Cancelled],
            self::Approved => [self::Submitting, self::Cancelling, self::Cancelled],
            self::Submitting => [self::Submitted, self::Confirmed, self::Failed, self::Unknown, self::Reconciling],
            self::Submitted => [self::Confirming, self::Confirmed, self::Failed, self::Unknown, self::Cancelling, self::Reconciling],
            self::Confirming => [self::Submitted, self::Confirmed, self::Failed, self::Unknown, self::Reconciling],
            self::Cancelling => [self::CancelConfirmed, self::Requested, self::Approved, self::Submitted, self::Unknown],
            self::CancelConfirmed => [self::Cancelled],
            self::Reconciling => [
                self::Submitting,
                self::Submitted,
                self::Confirming,
                self::Confirmed,
                self::Failed,
                self::Unknown,
            ],
            self::Unknown => [self::Submitting, self::Submitted, self::Confirming, self::Confirmed, self::Failed, self::Cancelling, self::Reconciling],
            self::Failed => [self::Requested],
            self::Confirmed, self::Cancelled => [],
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Confirmed, self::Cancelled], true);
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedTransitions(), true);
    }
}

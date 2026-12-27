<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Enums;

enum RewardBenefitGrantStatus: string
{
    case Reserved = 'reserved';
    case Issuing = 'issuing';
    case Issued = 'issued';
    case Revoking = 'revoking';
    case Consumed = 'consumed';
    case Revoked = 'revoked';
    case Expired = 'expired';

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Reserved => [self::Issuing, self::Issued, self::Revoked, self::Expired],
            self::Issuing => [self::Reserved, self::Issued],
            self::Issued => [self::Consumed, self::Revoking, self::Revoked, self::Expired],
            self::Revoking => [self::Issued, self::Revoked],
            self::Consumed, self::Revoked, self::Expired => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedTransitions(), true);
    }
}

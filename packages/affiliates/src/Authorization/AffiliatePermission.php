<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Authorization;

use AIArmada\CommerceSupport\Authorization\Contracts\DescribesPermission;

enum AffiliatePermission: string implements DescribesPermission
{
    case ViewAnalytics = 'affiliate.viewAnalytics';
    case ReviewEvidence = 'affiliate.reviewEvidence';
    case ManageCommission = 'affiliate.manageCommission';

    public function label(): string
    {
        return match ($this) {
            self::ViewAnalytics => 'View affiliate analytics',
            self::ReviewEvidence => 'Review conversion evidence',
            self::ManageCommission => 'Manage affiliate commissions',
        };
    }
}

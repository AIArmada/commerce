<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Stacking\Enums;

use AIArmada\Vouchers\Stacking\Contracts\StackingRuleInterface;
use AIArmada\Vouchers\Stacking\Rules\CampaignExclusionRule;
use AIArmada\Vouchers\Stacking\Rules\CategoryExclusionRule;
use AIArmada\Vouchers\Stacking\Rules\MaxDiscountPercentageRule;
use AIArmada\Vouchers\Stacking\Rules\MaxDiscountRule;
use AIArmada\Vouchers\Stacking\Rules\MaxVouchersRule;
use AIArmada\Vouchers\Stacking\Rules\MutualExclusionRule;
use AIArmada\Vouchers\Stacking\Rules\TypeRestrictionRule;
use AIArmada\Vouchers\Stacking\Rules\ValueThresholdRule;

enum StackingRuleType: string
{
    case MaxVouchers = 'max_vouchers';

    case MaxDiscount = 'max_discount';

    case MaxDiscountPercentage = 'max_discount_percentage';

    case MutualExclusion = 'mutual_exclusion';

    case TypeRestriction = 'type_restriction';

    case CategoryExclusion = 'category_exclusion';

    case CampaignExclusion = 'campaign_exclusion';

    case ValueThreshold = 'value_threshold';

    public function label(): string
    {
        return match ($this) {
            self::MaxVouchers => 'Maximum Vouchers',
            self::MaxDiscount => 'Maximum Discount Amount',
            self::MaxDiscountPercentage => 'Maximum Discount Percentage',
            self::MutualExclusion => 'Mutual Exclusion Groups',
            self::TypeRestriction => 'Voucher Type Restriction',
            self::CategoryExclusion => 'Category Exclusion',
            self::CampaignExclusion => 'Campaign Exclusion',
            self::ValueThreshold => 'Minimum Cart Value',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::MaxVouchers => 'Limits how many vouchers can be applied to a single cart.',
            self::MaxDiscount => 'Caps the total discount amount in absolute value.',
            self::MaxDiscountPercentage => 'Caps the total discount as a percentage of cart value.',
            self::MutualExclusion => 'Prevents vouchers from the same exclusion group from stacking.',
            self::TypeRestriction => 'Limits how many vouchers of each type can be applied.',
            self::CategoryExclusion => 'Prevents multiple vouchers targeting the same category.',
            self::CampaignExclusion => 'Prevents multiple vouchers from the same campaign.',
            self::ValueThreshold => 'Requires minimum cart value for voucher stacking.',
        };
    }

    /**
     * Get the rule class name.
     *
     * @return class-string<StackingRuleInterface>
     */
    public function getRuleClass(): string
    {
        return match ($this) {
            self::MaxVouchers => MaxVouchersRule::class,
            self::MaxDiscount => MaxDiscountRule::class,
            self::MaxDiscountPercentage => MaxDiscountPercentageRule::class,
            self::MutualExclusion => MutualExclusionRule::class,
            self::TypeRestriction => TypeRestrictionRule::class,
            self::CategoryExclusion => CategoryExclusionRule::class,
            self::CampaignExclusion => CampaignExclusionRule::class,
            self::ValueThreshold => ValueThresholdRule::class,
        };
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Stacking\Enums;

enum StackingMode: string
{
    case None = 'none';

    case Sequential = 'sequential';

    case Parallel = 'parallel';

    case BestDeal = 'best_deal';

    case Custom = 'custom';

    public function label(): string
    {
        return match ($this) {
            self::None => 'Single Voucher Only',
            self::Sequential => 'Sequential Stacking',
            self::Parallel => 'Parallel Stacking',
            self::BestDeal => 'Best Deal Auto-Select',
            self::Custom => 'Custom Policy',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::None => 'Only one voucher can be applied per cart.',
            self::Sequential => 'Vouchers are applied one after another, each reducing the remaining total.',
            self::Parallel => 'All vouchers are calculated based on the original cart total.',
            self::BestDeal => 'System automatically selects the best voucher combination for the customer.',
            self::Custom => 'Stacking behavior is determined by custom policy rules.',
        };
    }

    public function allowsMultipleVouchers(): bool
    {
        return $this !== self::None;
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Commissions\Actions;

use AIArmada\FilamentAffiliates\Features\Commissions\Settings\AffiliateCommissionSettings;

final readonly class UpdateAffiliateCommissionSettings
{
    /** @param array<array-key, array<string, mixed>> $rows */
    public function execute(bool $multiLevelEnabled, array $rows): void
    {
        $settings = app(AffiliateCommissionSettings::class);
        $settings->multi_level_enabled = $multiLevelEnabled;
        $settings->multi_level_rates = array_map(
            fn (array $row): float => (float) $row['rate'] / 100,
            array_values($rows),
        );
        $settings->save();
    }
}

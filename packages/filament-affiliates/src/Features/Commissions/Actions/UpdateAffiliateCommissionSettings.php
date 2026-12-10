<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Commissions\Actions;

use AIArmada\FilamentAffiliates\Features\Commissions\Settings\AffiliateCommissionSettings;

final readonly class UpdateAffiliateCommissionSettings
{
    public function __construct(private AffiliateCommissionSettings $settings) {}

    /** @param array<array-key, array<string, mixed>> $rows */
    public function execute(bool $multiLevelEnabled, array $rows): void
    {
        $settings = $this->settings;
        $settings->multi_level_enabled = $multiLevelEnabled;
        $settings->multi_level_rates = array_map(
            fn (array $row): float => (float) $row['rate'] / 100,
            array_values($rows),
        );
        $settings->save();
    }
}

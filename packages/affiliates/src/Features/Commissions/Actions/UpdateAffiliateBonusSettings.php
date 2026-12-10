<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Actions;

use AIArmada\Affiliates\Features\Commissions\Api\BonusSettingsAdministration;
use AIArmada\Affiliates\Settings\AffiliateBonusSettings;

final readonly class UpdateAffiliateBonusSettings implements BonusSettingsAdministration
{
    public function __construct(private AffiliateBonusSettings $settings) {}

    /**
     * @param  array<string, mixed>  $state
     * @return list<string>
     */
    public function execute(array $state): array
    {
        [$positions, $dropped] = $this->normalizePositions($state['top_performer_positions'] ?? []);

        $settings = $this->settings;
        $settings->topPerformerEnabled = (bool) ($state['top_performer_enabled'] ?? false);
        $settings->topPerformerPositions = $positions;
        $settings->topPerformerMinRevenue = max(0, (int) ($state['top_performer_min_revenue'] ?? 0));
        $settings->topPerformerMinRevenueCurrency = $this->normalizeCurrency($state['top_performer_min_revenue_currency'] ?? null);
        $settings->recruitmentEnabled = (bool) ($state['recruitment_enabled'] ?? false);
        $settings->recruitmentBonusPerRecruit = max(0, (int) ($state['recruitment_bonus_per_recruit'] ?? 0));
        $settings->recruitmentMinRecruits = max(1, (int) ($state['recruitment_min_recruits'] ?? 1));
        $settings->recruitmentMaxBonus = max(0, (int) ($state['recruitment_max_bonus'] ?? 0));
        $settings->consistencyEnabled = (bool) ($state['consistency_enabled'] ?? false);
        $settings->consistencyBonusAmount = max(0, (int) ($state['consistency_bonus_amount'] ?? 0));
        $settings->consistencyMinWeeks = max(1, (int) ($state['consistency_min_weeks'] ?? 1));
        $settings->consistencyMinConversionsPerWeek = max(1, (int) ($state['consistency_min_conversions_per_week'] ?? 1));
        $settings->growthEnabled = (bool) ($state['growth_enabled'] ?? false);
        $settings->growthBonusAmount = max(0, (int) ($state['growth_bonus_amount'] ?? 0));
        $settings->growthMinGrowthPercent = max(0.0, (float) ($state['growth_min_growth_percent'] ?? 0));
        $settings->growthMinPreviousRevenue = max(0, (int) ($state['growth_min_previous_revenue'] ?? 0));
        $settings->growthMinPreviousRevenueCurrency = $this->normalizeCurrency($state['growth_min_previous_revenue_currency'] ?? null);
        $settings->save();

        return $dropped;
    }

    /**
     * @return array{0: array<int, int>, 1: list<string>}
     */
    private function normalizePositions(mixed $positions): array
    {
        $clean = [];
        $dropped = [];

        foreach (is_array($positions) ? $positions : [] as $position => $value) {
            $position = (int) $position;

            if ($position < 1 || ! is_numeric($value) || (int) $value < 0) {
                $dropped[] = (string) $position;

                continue;
            }

            $clean[$position] = (int) $value;
        }

        ksort($clean);

        return [$clean, $dropped];
    }

    private function normalizeCurrency(mixed $currency): string
    {
        $currency = mb_strtoupper(mb_trim((string) $currency));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1
            ? $currency
            : mb_strtoupper((string) config('affiliates.currency.default', 'MYR'));
    }
}

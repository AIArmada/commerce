<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Actions;

use AIArmada\Affiliates\Features\Payouts\Api\PayoutSettingsAdministration;
use AIArmada\Affiliates\Settings\AffiliatePayoutSettings;

final readonly class UpdateAffiliatePayoutSettings implements PayoutSettingsAdministration
{
    public function __construct(private AffiliatePayoutSettings $settings) {}

    /**
     * @param  array<string, mixed>  $state
     * @return list<string>
     */
    public function execute(array $state): array
    {
        [$map, $dropped] = $this->normalizeMap($state['minimum_amounts_by_currency'] ?? []);

        $settings = $this->settings;
        $settings->minimumAmount = max(0, (int) ($state['minimum_amount'] ?? 0));
        $settings->minimumAmountsByCurrency = $map;
        $settings->save();

        return $dropped;
    }

    /**
     * @return array{0: array<string, int>, 1: list<string>}
     */
    private function normalizeMap(mixed $map): array
    {
        $clean = [];
        $dropped = [];

        foreach (is_array($map) ? $map : [] as $code => $value) {
            $code = mb_strtoupper(mb_trim((string) $code));

            if (preg_match('/^[A-Z]{3}$/', $code) !== 1 || ! is_numeric($value) || (int) $value < 0) {
                $dropped[] = $code !== '' ? $code : '(blank)';

                continue;
            }

            $clean[$code] = (int) $value;
        }

        return [$clean, $dropped];
    }
}

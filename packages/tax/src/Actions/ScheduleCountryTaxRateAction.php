<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\ResolveCountryTaxTransition;
use AIArmada\Tax\Queries\TaxOwnerScope;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use RuntimeException;

final readonly class ScheduleCountryTaxRateAction
{
    public function __construct(private ResolveCountryTaxTransition $transition) {}

    public function execute(
        string $country,
        string $zoneCode,
        string $taxClass,
        string $rateId,
        int | float $expectedRate,
        int | float $expectedNewRate,
        DateTimeInterface $effectiveFrom,
    ): string {
        $boundary = CarbonImmutable::instance($effectiveFrom)->utc();
        $owner = TaxOwnerScope::resolve([]);
        $connection = (new TaxZone)->getConnection();

        return $connection->transaction(function () use ($owner, $country, $zoneCode, $taxClass, $rateId, $expectedRate, $expectedNewRate, $boundary): string {
            ['current' => $current, 'zone' => $zone, 'next' => $next] = $this->transition->execute(
                $country,
                $zoneCode,
                $taxClass,
                $rateId,
                $expectedRate,
                $expectedNewRate,
                $boundary,
                lock: true,
            );

            $current->effective_until = $boundary;

            if (! $current->save()) {
                throw new RuntimeException('Closing the current rate was cancelled.');
            }

            unset($next['zone_code']);
            $replacement = new TaxRate;
            $replacement->fill(array_replace($next, ['zone_id' => $zone->id]));

            if ($owner !== null) {
                $replacement->assignOwner($owner);
            } elseif (! OwnerScopeConfigFactory::fromConfig('tax.owner')->enabled) {
                $replacement->forceFill(['owner_type' => $current->owner_type, 'owner_id' => $current->owner_id]);
            }

            if (! $replacement->save()) {
                throw new RuntimeException('Creating the scheduled rate was cancelled.');
            }

            return $replacement->id;
        });
    }
}

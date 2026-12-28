<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Valuation\EntryPoints\Console;

use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Enums\CostingMethod;
use AIArmada\Inventory\Features\Stock\Api\LocationOwnerBatch;
use AIArmada\Inventory\Features\Stock\Api\LocationVisibility;
use AIArmada\Inventory\Features\Valuation\Persistence\ValuationService;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Console\Command;

final class CreateValuationSnapshotCommand extends Command
{
    protected $signature = 'inventory:create-valuation-snapshot
                            {--method=fifo : The costing method (fifo, weighted_average, standard)}
                            {--location= : The location ID to create snapshot for (null for all locations)}
                            {--date= : The snapshot date (defaults to today)}';

    protected $description = 'Create a valuation snapshot for inventory reporting';

    public function handle(ValuationService $valuationService): int
    {
        $methodValue = $this->option('method') ?? 'fifo';
        $method = CostingMethod::tryFrom($methodValue);

        if (! $method instanceof CostingMethod || ! in_array($method, [CostingMethod::Fifo, CostingMethod::WeightedAverage, CostingMethod::Standard], true)) {
            $this->error("Invalid costing method: {$methodValue}");
            $this->info('Valid methods: fifo, weighted_average, standard');

            return self::FAILURE;
        }

        $locationId = $this->option('location');
        $date = $this->option('date')
            ? CarbonImmutable::parse($this->option('date'))
            : null;

        if ($locationId !== null) {
            return $this->withLocationOwner(
                $locationId,
                app(LocationVisibility::class),
                fn (): int => $this->createSnapshot($valuationService, $method, $locationId, $date),
            );
        }

        $this->info('Creating valuation snapshots...');
        $this->info("Costing method: {$method->label()}");

        $runner = app(LocationOwnerBatch::class);

        $result = $runner->forEach(function () use ($valuationService, $method, $date): int {
            return $this->createSnapshot($valuationService, $method, null, $date);
        });

        $failed = in_array(self::FAILURE, $result, true);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function withLocationOwner(string $locationId, LocationVisibility $locations, callable $callback): int
    {
        if (! InventoryOwnerScope::isEnabled()) {
            return $callback();
        }

        $currentOwner = InventoryOwnerScope::resolveOwner();

        if ($currentOwner !== null) {
            if (! $locations->isWritable($locationId)) {
                $this->error('Invalid location for the current owner context.');

                return self::FAILURE;
            }

            return OwnerContext::withOwner($currentOwner, $callback);
        }

        if (! OwnerContext::isExplicitGlobal()) {
            $this->error('Invalid location for the current owner context.');

            return self::FAILURE;
        }

        $location = $locations->ownerTuple($locationId);

        if ($location === null) {
            $this->error('Invalid location for the current owner context.');

            return self::FAILURE;
        }

        try {
            $owner = $location['owner_type'] === null && $location['owner_id'] === null
                ? null
                : OwnerContext::fromTypeAndIdOrFail($location['owner_type'], $location['owner_id']);
        } catch (Exception $exception) {
            $this->error("Failed to resolve the location owner: {$exception->getMessage()}");

            return self::FAILURE;
        }

        return OwnerContext::withOwner($owner, $callback);
    }

    private function createSnapshot(
        ValuationService $valuationService,
        CostingMethod $method,
        ?string $locationId,
        ?CarbonImmutable $date,
    ): int {
        try {
            $snapshot = $valuationService->createSnapshot($method, $locationId, $date);

            $this->newLine();
            $this->info('Valuation snapshot created successfully!');
            $this->newLine();

            $this->table(
                ['Metric', 'Value'],
                [
                    ['Snapshot ID', $snapshot->id],
                    ['Date', $snapshot->snapshot_date->format('Y-m-d')],
                    ['Costing Method', $snapshot->costing_method->label()],
                    ['SKU Count', number_format($snapshot->sku_count)],
                    ['Total Quantity', number_format($snapshot->total_quantity)],
                    ['Total Value', MoneyFormatter::formatMinorWithCode($snapshot->total_value_minor, $snapshot->currency)],
                    ['Average Unit Cost', MoneyFormatter::formatMinorWithCode($snapshot->average_unit_cost_minor, $snapshot->currency, 4)],
                ]
            );

            if ($snapshot->variance_from_previous_minor !== null) {
                $variancePercent = $snapshot->variancePercentage();
                $sign = $snapshot->isPositiveVariance() ? '+' : '';
                $this->info(sprintf(
                    'Variance from previous: %s%s (%s%s%%)',
                    $sign,
                    MoneyFormatter::formatMinorWithCode($snapshot->variance_from_previous_minor, $snapshot->currency),
                    $sign,
                    number_format($variancePercent ?? 0, 2)
                ));
            }

            return self::SUCCESS;
        } catch (Exception $e) {
            $this->error("Failed to create valuation snapshot: {$e->getMessage()}");

            return self::FAILURE;
        }
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Tax\Commands;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Tax\Actions\InstallCountryTaxAction;
use AIArmada\Tax\Services\TaxCountryRegistry;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class InstallCountryTaxCommand extends Command
{
    protected $signature = 'tax:install-country {country? : ISO2 country code} {--default : Mark the new primary zone as default} {--list : List available country tax systems}';

    protected $description = 'Install a non-destructive country tax starter preset';

    public function handle(TaxCountryRegistry $registry, InstallCountryTaxAction $installer): int
    {
        if ($this->option('list')) {
            $rows = [];

            foreach ($registry->all() as $code => $system) {
                if ($system->preset() !== null) {
                    $rows[] = [$code, $system->name(), $system->type()->label(), $system->currency()];
                }
            }

            $this->table(['Code', 'System', 'Type', 'Currency'], $rows);

            return self::SUCCESS;
        }

        $country = $this->argument('country');

        if (! is_string($country) || mb_trim($country) === '') {
            $this->error('Provide a country code or use --list.');

            return self::FAILURE;
        }

        try {
            $install = fn () => $installer->execute($country, (bool) $this->option('default'));
            $result = OwnerContext::resolve() === null ? OwnerContext::withOwner(null, $install) : $install();
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(['Records', 'Created', 'Skipped'], [
            ['Classes', $result->classesCreated, $result->classesSkipped],
            ['Zones', $result->zonesCreated, $result->zonesSkipped],
            ['Rates', $result->ratesCreated, $result->ratesSkipped],
        ]);

        return self::SUCCESS;
    }
}

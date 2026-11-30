<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\EntryPoints\Commands;

use AIArmada\Addressing\Contracts\CountryGeographySeeder;
use AIArmada\Addressing\Support\ConsoleSeedProgress;
use Illuminate\Console\Command;

class SeedCountryGeographiesCommand extends Command
{
    protected $signature = 'address:seed-geographies
        {country? : Optional ISO2 country code to seed (e.g. MY). Seeds all configured providers when omitted.}';

    protected $description = 'Seed state/city data from configured geography providers';

    public function handle(CountryGeographySeeder $action): int
    {
        $country = $this->argument('country');

        if ($country !== null && ! is_string($country)) {
            $this->error('Country code must be a string.');

            return self::FAILURE;
        }

        $result = $action->execute($country, ConsoleSeedProgress::for($this->output));

        if ($result['seeded'] === []) {
            $this->warn('No providers matched.');

            return self::FAILURE;
        }

        $this->info('Seeded: ' . implode(', ', $result['seeded']));

        foreach ($result['areas'] as $countryCode => $areaCounts) {
            $this->line(sprintf(
                '  %s areas: %d created, %d updated, %d skipped',
                $countryCode,
                $areaCounts['created'],
                $areaCounts['updated'],
                $areaCounts['skipped'],
            ));
        }

        return self::SUCCESS;
    }
}

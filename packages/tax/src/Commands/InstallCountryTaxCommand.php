<?php

declare(strict_types=1);

namespace AIArmada\Tax\Commands;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Tax\Actions\InstallCountryTaxAction;
use AIArmada\Tax\Queries\ReviewCountryTaxRates;
use AIArmada\Tax\Services\TaxCountryRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

final class InstallCountryTaxCommand extends Command
{
    protected $signature = 'tax:install-country {country? : ISO2 country code} {--default : Mark the new primary zone as default} {--list : List available country tax systems} {--coverage : List tax coverage for all seeded Addressing countries} {--review : Compare installed rates without changing records} {--global : Explicitly install in global scope} {--owner-type= : Owner morph alias or model class} {--owner-id= : Persisted owner ID}';

    protected $description = 'Install a non-destructive country tax starter preset';

    public function handle(TaxCountryRegistry $registry, InstallCountryTaxAction $installer, ReviewCountryTaxRates $reviewer): int
    {
        if ($this->option('review') && ($this->option('list') || $this->option('coverage') || $this->option('default'))) {
            $this->error('--review cannot be combined with --list, --coverage or --default.');

            return self::FAILURE;
        }

        if ($this->option('coverage')) {
            $rows = $registry->geographicCoverage();

            if ($rows === []) {
                $this->error('Seed Addressing country reference data before listing geographic tax coverage.');

                return self::FAILURE;
            }

            $this->table(['Code', 'Country', 'Bundled coverage', 'Bundled review'], $rows);
            $this->info('Unreviewed is not a zero-tax determination. Configure and verify applicable rates before collecting tax.');

            return self::SUCCESS;
        }

        if ($this->option('list')) {
            $rows = [];

            foreach ($registry->all() as $code => $system) {
                if ($system->hasPreset()) {
                    $review = $registry->bundledReview($code);
                    $rows[] = [$code, $system->name(), $system->type()->label(), $system->currency(), $review['coverage'] ?? 'Unlisted', $review['reviewed_on'] ?? 'Unlisted'];
                }
            }

            $this->table(['Code', 'System', 'Type', 'Currency', 'Bundled coverage', 'Bundled review'], $rows);

            return self::SUCCESS;
        }

        $country = $this->argument('country');

        if (! is_string($country) || mb_trim($country) === '') {
            $this->error('Provide a country code or use --list.');

            return self::FAILURE;
        }

        try {
            $install = fn () => $this->option('review')
                ? $reviewer->execute($country)
                : $installer->execute($country, (bool) $this->option('default'));
            $global = (bool) $this->option('global');
            $ownerType = $this->option('owner-type');
            $ownerId = $this->option('owner-id');

            if (($ownerType === null) !== ($ownerId === null) || ($global && $ownerType !== null)
                || (is_string($ownerType) && mb_trim($ownerType) === '') || (is_string($ownerId) && mb_trim($ownerId) === '')) {
                throw new InvalidArgumentException('Use either --global or both --owner-type and --owner-id.');
            }

            if (! OwnerScopeConfigFactory::fromConfig('tax.owner')->enabled && $ownerType !== null) {
                throw new InvalidArgumentException('Owner targeting requires tax owner scoping to be enabled.');
            }

            if ($global) {
                $result = OwnerContext::withOwner(null, $install);
            } elseif (is_string($ownerType) && is_string($ownerId)) {
                $owner = OwnerContext::fromTypeAndIdOrFail($ownerType, $ownerId);
                $result = OwnerContext::withOwner($owner, $install);
            } else {
                if (OwnerScopeConfigFactory::fromConfig('tax.owner')->enabled && OwnerContext::resolve() === null && ! OwnerContext::isExplicitGlobal()) {
                    throw new InvalidArgumentException('No tax owner is resolved. Specify --global or both --owner-type and --owner-id.');
                }

                $result = $install();
            }
        } catch (InvalidArgumentException | ModelNotFoundException | AuthorizationException | ValidationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (RuntimeException $exception) {
            report($exception);
            $this->error('Tax operation failed; no changes were committed.');

            return self::FAILURE;
        }

        if (is_array($result)) {
            $this->table(['Zone', 'Class', 'Installed', 'Preset', 'Status', 'Installed rate IDs'], $result);
            $this->info('Read-only comparison. Differences require merchant review; no rates were changed.');

            return self::SUCCESS;
        }

        $this->table(['Records', 'Created', 'Skipped'], [
            ['Classes', $result->classesCreated, $result->classesSkipped],
            ['Zones', $result->zonesCreated, $result->zonesSkipped],
            ['Rates', $result->ratesCreated, $result->ratesSkipped],
        ]);

        return self::SUCCESS;
    }
}

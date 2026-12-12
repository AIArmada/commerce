<?php

declare(strict_types=1);

namespace AIArmada\Tax\Commands;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Tax\Actions\ScheduleCountryTaxRateAction;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

final class ScheduleCountryTaxRateCommand extends Command
{
    protected $signature = 'tax:schedule-country-rate {country} {zone} {class} {rate-id} {expected-rate : Existing rate in basis points} {expected-new-rate : Reviewed successor in basis points} {effective-from : Exact preset UTC timestamp} {--confirm : Explicitly approve the transition} {--global : Explicit global scope} {--owner-type=} {--owner-id=}';

    protected $description = 'Schedule a reviewed future country preset transition without changing historical rates';

    public function handle(ScheduleCountryTaxRateAction $action): int
    {
        if (! $this->option('confirm')) {
            $this->error('Review the installed rates and pass --confirm to schedule a transition.');

            return self::FAILURE;
        }

        $country = $this->input->getArgument('country');
        $zone = $this->input->getArgument('zone');
        $class = $this->input->getArgument('class');
        $rateId = $this->input->getArgument('rate-id');
        $rate = $this->input->getArgument('expected-rate');
        $newRate = $this->input->getArgument('expected-new-rate');
        $from = $this->input->getArgument('effective-from');
        $global = (bool) $this->option('global');
        $ownerType = $this->option('owner-type');
        $ownerId = $this->option('owner-id');

        if (! is_string($country) || ! is_string($zone) || ! is_string($class) || ! is_string($rateId)
            || ! is_string($rate) || preg_match('/^\d+(?:\.\d)?$/D', $rate) !== 1
            || ! is_string($newRate) || preg_match('/^\d+(?:\.\d)?$/D', $newRate) !== 1
            || ! is_string($from) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $from) !== 1) {
            $this->error('Provide both rates in basis points and an exact UTC timestamp.');

            return self::FAILURE;
        }

        try {
            if (($ownerType === null) !== ($ownerId === null) || ($global && $ownerType !== null)
                || (is_string($ownerType) && mb_trim($ownerType) === '') || (is_string($ownerId) && mb_trim($ownerId) === '')) {
                throw new InvalidArgumentException('Use either --global or both --owner-type and --owner-id.');
            }

            if (! OwnerScopeConfigFactory::fromConfig('tax.owner')->enabled && $ownerType !== null) {
                throw new InvalidArgumentException('Owner targeting requires tax owner scoping to be enabled.');
            }

            $boundary = CarbonImmutable::parse($from, 'UTC');

            if ($boundary->format('Y-m-d\TH:i:s\Z') !== $from) {
                throw new InvalidArgumentException('Invalid UTC timestamp.');
            }

            $schedule = fn (): string => $action->execute($country, $zone, $class, $rateId, (float) $rate, (float) $newRate, $boundary);

            if ($global) {
                $id = OwnerContext::withOwner(null, $schedule);
            } elseif (is_string($ownerType) && is_string($ownerId)) {
                $id = OwnerContext::withOwner(OwnerContext::fromTypeAndIdOrFail($ownerType, $ownerId), $schedule);
            } else {
                if (OwnerScopeConfigFactory::fromConfig('tax.owner')->enabled && OwnerContext::resolve() === null && ! OwnerContext::isExplicitGlobal()) {
                    throw new InvalidArgumentException('No tax owner is resolved. Specify --global or both --owner-type and --owner-id.');
                }

                $id = $schedule();
            }
        } catch (InvalidArgumentException | ModelNotFoundException | AuthorizationException | ValidationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (RuntimeException $exception) {
            report($exception);
            $this->error('Tax operation failed; no changes were committed.');

            return self::FAILURE;
        }

        $this->info('Scheduled rate: ' . $id);

        return self::SUCCESS;
    }
}

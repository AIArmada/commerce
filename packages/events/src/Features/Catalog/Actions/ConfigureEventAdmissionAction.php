<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Contracts\EventTicketingDriver;
use AIArmada\Events\Data\RegistrationMode;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventAccessPolicy;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Platform\EventCommercePolicy;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use AIArmada\Ticketing\Data\PricingMode;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use InvalidArgumentException;
use RuntimeException;

final readonly class ConfigureEventAdmissionAction
{
    public function __construct(
        private EventTicketingDriver $ticketing,
        private MapsApi $seatMaps,
        private TicketTypeApi $seatOptions,
    ) {}

    /**
     * @param  list<array{code: string, name: string, description: ?string, price: int, max_quantity: ?int, quota: ?int, seating_mode: string}>  $tickets
     * @param  array<string, mixed>  $seating
     */
    public function handle(string $eventId, RegistrationMode $registrationMode, PricingMode $pricingMode, array $tickets, array $seating = []): void
    {
        if ($tickets === []) {
            throw new InvalidArgumentException('At least one ticket type is required.');
        }

        EventCommercePolicy::assertRegistrationMode($registrationMode, $pricingMode);

        $this->validateSeatingConfiguration($tickets, $seating);
        $eventClass = ModelResolver::eventClass();
        $connection = (new $eventClass)->getConnection();

        foreach ([ModelResolver::occurrenceClass(), EventAccessPolicy::class, ModelClassGuard::assertModelClass($this->seatOptions->ticketTypeModelClass())] as $class) {
            if ((new $class)->getConnection() !== $connection) {
                throw new RuntimeException('Event admission requires a shared database connection.');
            }
        }

        $connection->transaction(function () use ($eventId, $registrationMode, $pricingMode, $tickets, $seating): void {
            $event = EventWriteGuard::findOrFail($eventId, lockForUpdate: true);

            if (! $event instanceof Event) {
                throw new RuntimeException('The configured event model must extend Event.');
            }

            $this->configure($event, $registrationMode, $pricingMode, $tickets, $seating);
        });
    }

    /**
     * @param  list<array{code: string, name: string, description: ?string, price: int, max_quantity: ?int, quota: ?int, seating_mode: string}>  $tickets
     * @param  array<string, mixed>  $seating
     */
    private function configure(Event $event, RegistrationMode $registrationMode, PricingMode $pricingMode, array $tickets, array $seating): void
    {
        $occurrence = $event->primaryOccurrence()->lockForUpdate()->first();

        if (! $occurrence instanceof EventOccurrence) {
            throw new InvalidArgumentException('The event occurrence could not be configured.');
        }

        $fingerprint = hash('sha256', json_encode($this->canonicalize([
            'occurrence_id' => (string) $occurrence->getKey(),
            'registration_mode' => $registrationMode->value,
            'pricing_mode' => $pricingMode->value,
            'tickets' => $tickets,
            'seating' => $seating,
        ]), JSON_THROW_ON_ERROR));

        $existingFingerprint = $event->getAttribute('admission_configuration_hash');

        if ($existingFingerprint !== null) {
            if ($existingFingerprint !== $fingerprint) {
                throw new InvalidArgumentException('Event admission has already been configured with different inputs.');
            }

            return;
        }

        $totalQuota = 0;
        $requiresSeating = false;
        $codes = [];

        foreach ($tickets as $ticket) {
            if (mb_trim($ticket['name']) === '' || mb_trim($ticket['code']) === '' || isset($codes[$ticket['code']]) || $ticket['price'] < 0 || ($pricingMode === PricingMode::Free && $ticket['price'] !== 0) || ($pricingMode === PricingMode::Paid && $ticket['price'] === 0) || ($ticket['quota'] !== null && $ticket['quota'] < 0) || ($ticket['max_quantity'] !== null && $ticket['max_quantity'] < 1)) {
                throw new InvalidArgumentException('Invalid or duplicate admission ticket configuration.');
            }

            $codes[$ticket['code']] = true;
            $requiresSeating = $requiresSeating || SeatingMode::from($ticket['seating_mode'])->requiresAllocation();
            $totalQuota += $ticket['quota'] ?? 0;
        }

        $capacity = $totalQuota > 0 ? $totalQuota : null;
        $flags = [
            'pricing_mode' => $pricingMode,
            'registration_mode' => $registrationMode,
            'issue_passes_for_free' => true,
        ];

        if (! $occurrence->forceFill([...$flags, 'capacity' => $capacity])->save() || ! $event->forceFill([...$flags, 'admission_configuration_hash' => $fingerprint])->save()) {
            throw new RuntimeException('Admission scope persistence was cancelled.');
        }

        $map = $requiresSeating ? $this->seatMaps->createAdmissionSeatMap(
            new RecordReference($event->getMorphClass(), (string) $event->getKey()),
            $seating,
        ) : null;

        if ($map !== null) {
            $this->validateSeatingCapacity($tickets, $map->id);
        }

        $policy = $event->accessPolicies()->whereNull('event_occurrence_id')->whereNull('event_session_id')->firstOrNew(['event_id' => $event->getKey()]);
        $policy->fill([
            'registration_required' => $registrationMode === RegistrationMode::Required,
            'payment_required' => $pricingMode === PricingMode::Paid,
            'ticket_required' => $registrationMode !== RegistrationMode::None,
            'seating_required' => $requiresSeating,
            'capacity' => $capacity,
            'walk_in_allowed' => $registrationMode === RegistrationMode::None,
        ]);

        if (! $policy->save()) {
            throw new RuntimeException('Admission policy persistence was cancelled.');
        }

        $sections = $map !== null ? $this->seatMaps->seatSectionsForSeatMap($map->id) : [];
        $section = $sections[0] ?? null;

        foreach ($tickets as $ticket) {
            $mode = SeatingMode::from($ticket['seating_mode']);
            $id = $this->ticketing->ensureTicketType('occurrence', (string) $occurrence->getKey(), [
                'code' => $ticket['code'],
                'name' => $ticket['name'],
                'description' => $ticket['description'],
                'price' => $ticket['price'],
                'currency' => (string) config('ticketing.defaults.currency', 'MYR'),
                'max_quantity' => $ticket['max_quantity'],
                'min_quantity' => 1,
                'seating_mode' => $mode,
                'quota' => $ticket['quota'] ?? 0,
                'status' => 'active',
                'visibility' => 'public',
            ]);

            if ($mode === SeatingMode::GeneralAdmission) {
                if ($map === null || $section === null) {
                    throw new InvalidArgumentException('At least one seating section is required.');
                }

                $this->seatOptions->attachTicketTypeSeatSection(
                    new RecordReference($occurrence->getMorphClass(), (string) $occurrence->getKey()),
                    new RecordReference($event->getMorphClass(), (string) $event->getKey()),
                    $id,
                    $map->id,
                    $section->id,
                    $ticket['max_quantity'],
                );
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function canonicalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        return $value;
    }

    /**
     * @param  array<int, array{seating_mode: string}>  $tickets
     * @param  array<string, mixed>  $seating
     */
    private function validateSeatingConfiguration(array $tickets, array $seating): void
    {
        $seatingModes = array_values(array_filter(
            array_map(static fn (array $ticket): string => $ticket['seating_mode'], $tickets),
            static fn (string $mode): bool => $mode !== SeatingMode::None->value,
        ));

        if ($seatingModes === []) {
            return;
        }

        $mapMode = (string) ($seating['mode'] ?? '');
        $hasGeneralAdmission = in_array(SeatingMode::GeneralAdmission->value, $seatingModes, true);
        $hasAssignedSeats = (bool) array_intersect(
            $seatingModes,
            [SeatingMode::Assigned->value, SeatingMode::Hybrid->value],
        );

        $expectedModes = match (true) {
            $hasGeneralAdmission && $hasAssignedSeats => [SeatingMode::Hybrid->value],
            $hasGeneralAdmission => [SeatingMode::GeneralAdmission->value],
            default => [SeatingMode::Assigned->value, SeatingMode::Hybrid->value],
        };

        if (! in_array($mapMode, $expectedModes, true)) {
            throw new InvalidArgumentException('The seating map mode does not support the selected ticket seating modes.');
        }
    }

    /** @param  list<array{quota: ?int, seating_mode: string}>  $tickets */
    private function validateSeatingCapacity(array $tickets, string $seatMapId): void
    {
        $requestedCapacity = array_sum(array_map(
            static fn (array $ticket): int => (int) ($ticket['quota'] ?? 0),
            array_values(array_filter(
                $tickets,
                static fn (array $ticket): bool => $ticket['seating_mode'] !== SeatingMode::None->value,
            )),
        ));
        $availableCapacity = (int) array_sum(array_map(
            static fn ($section): int => $section->capacity,
            $this->seatMaps->seatSectionsForSeatMap($seatMapId),
        ));

        if ($requestedCapacity > 0 && $requestedCapacity > $availableCapacity) {
            throw new InvalidArgumentException('Ticket capacity cannot exceed the seating map capacity.');
        }
    }
}

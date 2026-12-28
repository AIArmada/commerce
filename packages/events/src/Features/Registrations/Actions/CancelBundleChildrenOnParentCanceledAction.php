<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Contracts\RegistrationServiceInterface;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\Cancelled;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\RegistrationStatus as RegistrationStatusState;
use AIArmada\Events\Platform\EventOwnerResolver;

final class CancelBundleChildrenOnParentCanceledAction
{
    public function __construct(
        private readonly RegistrationServiceInterface $registrations,
    ) {}

    public function handle(string $registrationId, string $eventId): void
    {
        /** @var EventRegistration|null $registration */
        $registration = EventRegistration::query()->whereKey($registrationId)->first();

        if (! $registration instanceof EventRegistration || ! $registration->is_bundle_root) {
            return;
        }

        $children = EventRegistration::query()
            ->where('parent_registration_id', $registrationId)
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->get(['id', 'status'])
            ->filter(static function (EventRegistration $child): bool {
                $status = $child->getAttribute('status');

                return $status instanceof RegistrationStatusState
                    && $status->canTransitionTo(Cancelled::class);
            })
            ->map(static fn (EventRegistration $child): string => (string) $child->getKey())
            ->values()
            ->all();

        if ($children === []) {
            return;
        }

        OwnerContext::withOwner(EventOwnerResolver::resolve($eventId), function () use ($children): void {
            foreach ($children as $childId) {
                $this->registrations->cancel($childId, 'Parent registration cancelled');
            }
        });
    }
}

<?php

declare(strict_types=1);

use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Published;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\Confirmed;
use AIArmada\FilamentEvents\Support\EventStatePresentation;

it('maps occurrence and registration state objects and values in the Filament adapter', function (): void {
    expect(EventStatePresentation::occurrenceColor(new Published(new EventOccurrence)))->toBe('success')
        ->and(EventStatePresentation::occurrenceColor('scheduled'))->toBe('info')
        ->and(EventStatePresentation::occurrenceColor('delayed'))->toBe('warning')
        ->and(EventStatePresentation::occurrenceColor('cancelled'))->toBe('danger')
        ->and(EventStatePresentation::occurrenceColor('archived'))->toBe('gray')
        ->and(EventStatePresentation::registrationColor(new Confirmed(new EventRegistration)))->toBe('success')
        ->and(EventStatePresentation::registrationColor('refund_pending'))->toBe('warning')
        ->and(EventStatePresentation::registrationColor('refunded'))->toBe('danger')
        ->and(EventStatePresentation::registrationColor(null))->toBe('gray');
});

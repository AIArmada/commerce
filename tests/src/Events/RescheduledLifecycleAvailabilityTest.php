<?php

declare(strict_types=1);

use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\OccurrenceStatus;
use AIArmada\Events\Platform\LifecyclePolicy;

it('treats confirmed rescheduled scopes as operationally available', function (): void {
    $policy = app(LifecyclePolicy::class);

    expect($policy->canAcceptRegistrationsForEvent('rescheduled'))->toBeTrue()
        ->and($policy->canAcceptRegistrationsForEvent('postponed'))->toBeFalse()
        ->and($policy->canAcceptRegistrations('rescheduled'))->toBeTrue()
        ->and($policy->canAcceptRegistrationsForSession('rescheduled'))->toBeTrue()
        ->and($policy->canCheckIn('rescheduled'))->toBeTrue()
        ->and($policy->canWalkIn('rescheduled'))->toBeTrue()
        ->and($policy->canAcceptRegistrations('postponed'))->toBeFalse()
        ->and($policy->canCheckIn('postponed'))->toBeFalse()
        ->and($policy->canWalkIn('postponed'))->toBeFalse();
});

it('allows confirmed rescheduled occurrences to be postponed, delayed or completed', function (): void {
    $config = OccurrenceStatus::config();

    expect($config->isTransitionAllowed('rescheduled', 'postponed'))->toBeTrue()
        ->and($config->isTransitionAllowed('rescheduled', 'delayed'))->toBeTrue()
        ->and($config->isTransitionAllowed('delayed', 'postponed'))->toBeTrue()
        ->and($config->isTransitionAllowed('rescheduled', 'completed'))->toBeTrue()
        ->and($config->isTransitionAllowed('rescheduled', 'published'))->toBeTrue();
});

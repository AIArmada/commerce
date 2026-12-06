<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Features\UserPreferences\Actions\DeleteNotificationPreference;
use AIArmada\CommerceSupport\Features\UserPreferences\Actions\DeleteSavedSearch;
use AIArmada\CommerceSupport\Features\UserPreferences\Actions\UpdateSavedSearch;
use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;

it('rejects unpersisted users during saved search and notification preference mutations', function (): void {
    $user = new User([
        'name' => 'Draft User',
        'email' => 'draft-user@example.com',
        'password' => 'secret',
    ]);

    expect($user->exists)->toBeFalse();

    expect(fn () => (new UpdateSavedSearch)->execute($user, 'search-id', ['name' => 'x']))
        ->toThrow(InvalidArgumentException::class, 'User must be persisted.');

    expect(fn () => (new DeleteSavedSearch)->execute($user, 'search-id'))
        ->toThrow(InvalidArgumentException::class, 'User must be persisted.');

    expect(fn () => (new DeleteNotificationPreference)->execute($user, 'preference-id'))
        ->toThrow(InvalidArgumentException::class, 'User must be persisted.');
});

it('stores free text and structured filters separately with typed geographic attributes', function (): void {
    $search = new SavedSearch([
        'name' => 'Nearby',
        'query' => 'Example',
        'filters' => ['category' => ['one']],
        'radius_km' => 15,
        'lat' => 3.1234567,
        'lng' => 101.7654321,
        'notify' => 'weekly',
    ]);

    expect($search->query)->toBe('Example')
        ->and($search->filters)->toBe(['category' => ['one']])
        ->and($search->radius_km)->toBe(15)
        ->and($search->lat)->toBe(3.1234567)
        ->and($search->lng)->toBe(101.7654321)
        ->and($search->notify)->toBe('weekly')
        ->and((new SavedSearch)->notify)->toBe('daily');
});

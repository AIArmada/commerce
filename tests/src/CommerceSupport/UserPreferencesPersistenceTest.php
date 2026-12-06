<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Features\UserPreferences\Actions\CreateSavedSearch;
use AIArmada\CommerceSupport\Features\UserPreferences\Actions\DeleteNotificationPreference;
use AIArmada\CommerceSupport\Features\UserPreferences\Actions\DeleteOwnerSavedSearchesAction;
use AIArmada\CommerceSupport\Features\UserPreferences\Actions\DeleteSavedSearch;
use AIArmada\CommerceSupport\Features\UserPreferences\Actions\RestoreOwnerSavedSearchesAction;
use AIArmada\CommerceSupport\Features\UserPreferences\Actions\UpdateSavedSearch;
use AIArmada\CommerceSupport\Features\UserPreferences\Exceptions\SavedSearchQuotaExceeded;
use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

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

it('serializes owner mutations and restores validated saved search records within quota', function (): void {
    (require dirname(__DIR__, 3) . '/packages/commerce-support/database/migrations/1970_01_01_000005_create_saved_searches_table.php.stub')->up();
    config()->set('commerce-support.saved_searches.max_per_owner', 1);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $create = app(CreateSavedSearch::class);
    $update = app(UpdateSavedSearch::class);
    $search = $create->execute($owner, [
        'name' => 'Nearby',
        'query' => 'Library',
        'filters' => ['category' => 'books'],
        'radius_km' => 20,
        'lat' => 3.1,
        'lng' => 101.5,
        'notify' => 'weekly',
        'user_id' => $other->getKey(),
    ]);
    $id = (string) $search->getKey();

    expect($search->user_id)->toBe((string) $owner->getKey())
        ->and($search->fresh()->query)->toBe('Library')
        ->and(fn () => $create->execute($owner, ['name' => 'Extra']))->toThrow(SavedSearchQuotaExceeded::class)
        ->and(fn () => $update->execute($other, $id, ['name' => 'Tampered']))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $update->execute($owner, $id, ['lat' => null]))->toThrow(ValidationException::class);

    $updated = $update->execute($owner, $id, ['radius_km' => 50]);
    $snapshot = $updated->attributesToArray();
    app(DeleteOwnerSavedSearchesAction::class)->execute($owner);

    expect(SavedSearch::query()->whereKey($id)->exists())->toBeFalse();

    app(RestoreOwnerSavedSearchesAction::class)->execute($owner, [$snapshot, $snapshot]);
    $restored = SavedSearch::query()->findOrFail($id);

    expect($restored->radius_km)->toBe(50)
        ->and($restored->filters)->toBe(['category' => 'books'])
        ->and($restored->notify)->toBe('weekly')
        ->and($restored->created_at?->toISOString())->toBe($updated->created_at?->toISOString())
        ->and(SavedSearch::query()->whereMorphedTo('user', $owner)->count())->toBe(1);
});

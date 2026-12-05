<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\ExtractionRaceDatabase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Contracts\DestinationResolver;
use AIArmada\Communications\Features\RecipientRouting\Actions\SaveRecipientDestination;
use AIArmada\Communications\Features\RecipientRouting\Actions\SaveRecipientPreference;
use AIArmada\Communications\Features\RecipientRouting\Actions\SyncSystemEmailDestination;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceData;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceKey;
use Illuminate\Auth\Access\AuthorizationException;

it('routes to verified destinations ahead of unverified ones and protects recipient identity', function (): void {
    $recipient = User::factory()->create();
    $other = User::factory()->create();

    OwnerContext::withOwner(null, function () use ($recipient, $other): void {
        $action = app(SaveRecipientDestination::class);
        $verified = $action->create($recipient, [
            'channel' => 'mail',
            'address' => 'verified@example.com',
            'verified_at' => now(),
            'is_primary' => true,
            'recipient_id' => $other->getKey(),
        ]);

        $action->create($recipient, [
            'channel' => 'mail',
            'address' => 'unverified@example.com',
            'is_primary' => true,
        ]);

        expect($verified->recipient_id)->toBe($recipient->getKey())
            ->and(app(DestinationResolver::class)->resolve($recipient, 'mail')?->destination)->toBe('verified@example.com');

        expect(fn () => $action->update($other, $verified, ['address' => 'forged@example.com']))
            ->toThrow(AuthorizationException::class);

        $preference = app(SaveRecipientPreference::class)->create($recipient, ['category' => 'marketing']);
        expect($preference->channel)->toBeNull();
        expect(fn () => app(SaveRecipientPreference::class)->update($other, $preference, ['category' => 'marketing']))
            ->toThrow(AuthorizationException::class);
    });
});

it('upserts typed preferences without changing other recipients or omitted fields', function (): void {
    $recipient = User::factory()->create();
    $other = User::factory()->create();

    OwnerContext::withOwner(null, function () use ($recipient, $other): void {
        $action = app(SaveRecipientPreference::class);
        $key = new RecipientPreferenceKey(scopeType: 'family', scopeKey: 'news');
        $first = $action->upsert($recipient, $key, new RecipientPreferenceData(locale: 'en', metadata: ['cadence' => 'daily']));
        $action->upsert($other, $key, new RecipientPreferenceData(locale: 'ms'));
        $updated = $action->upsert($recipient, $key, new RecipientPreferenceData(enabledAt: now()));
        expect($updated->getKey())->toBe($first->getKey())
            ->and($updated->locale)->toBe('en')
            ->and($updated->metadata)->toBe(['cadence' => 'daily'])
            ->and($action->ensure($recipient, $key, new RecipientPreferenceData(locale: 'ms'))->locale)->toBe('en');
    });
});

it('preserves manually managed email destinations when synchronizing account email', function (): void {
    $recipient = User::factory()->create();

    OwnerContext::withOwner(null, function () use ($recipient): void {
        $manual = app(SaveRecipientDestination::class)->create($recipient, ['channel' => 'email', 'address' => 'manual@example.com']);
        $sync = app(SyncSystemEmailDestination::class);
        $sync->handle($recipient, 'account@example.com', now());
        $sync->handle($recipient, 'new@example.com', null);
        expect($manual->fresh())->not->toBeNull();
        $sync->handle($recipient, null, null);
        expect($manual->fresh()?->address)->toBe('manual@example.com');
    });
});

it('serializes concurrent preference upsert and ensure without duplicate rows', function (): void {
    ExtractionRaceDatabase::run('communications', function (ExtractionRaceDatabase $race): void {
        $recipient = User::create(['name' => 'Recipient', 'email' => 'race@example.test', 'password' => 'secret']);
        $target = fn (): User => User::query()->findOrFail($recipient->getKey());
        $key = new RecipientPreferenceKey(scopeType: 'family', scopeKey: 'news');
        $upsert = fn () => OwnerContext::withOwner(null, fn () => app(SaveRecipientPreference::class)->upsert($target(), $key, new RecipientPreferenceData(locale: 'en')));
        $ensure = fn () => OwnerContext::withOwner(null, fn () => app(SaveRecipientPreference::class)->ensure($target(), $key, new RecipientPreferenceData(locale: 'ms')));

        $race->blocked($upsert, $ensure);
        $first = $race->onSecond($ensure);
        expect($first->locale)->toBe('en');

        $race->blocked($ensure, $upsert);
        $updated = $race->onSecond($upsert);

        expect($updated->getKey())->toBe($first->getKey())
            ->and($updated->locale)->toBe('en')
            ->and($updated->newQueryWithoutScopes()->count())->toBe(1);
    });
});

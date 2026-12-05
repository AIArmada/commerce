<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Contracts\DestinationResolver;
use AIArmada\Communications\Features\RecipientRouting\Actions\SaveRecipientDestination;
use AIArmada\Communications\Features\RecipientRouting\Actions\SaveRecipientPreference;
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
        $key = new \AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceKey(scopeType: 'family', scopeKey: 'news');
        $first = $action->upsert($recipient, $key, new \AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceData(locale: 'en', metadata: ['cadence' => 'daily']));
        $action->upsert($other, $key, new \AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceData(locale: 'ms'));
        $updated = $action->upsert($recipient, $key, new \AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceData(enabledAt: now()));
        expect($updated->getKey())->toBe($first->getKey())
            ->and($updated->locale)->toBe('en')
            ->and($updated->metadata)->toBe(['cadence' => 'daily'])
            ->and($action->ensure($recipient, $key, new \AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceData(locale: 'ms'))->locale)->toBe('en');
    });
});

it('preserves manually managed email destinations when synchronizing account email', function (): void {
    $recipient = User::factory()->create();

    OwnerContext::withOwner(null, function () use ($recipient): void {
        $manual = app(SaveRecipientDestination::class)->create($recipient, ['channel' => 'email', 'address' => 'manual@example.com']);
        $sync = app(\AIArmada\Communications\Features\RecipientRouting\Actions\SyncSystemEmailDestination::class);
        $sync->handle($recipient, 'account@example.com', now());
        $sync->handle($recipient, 'new@example.com', null);
        expect($manual->fresh())->not->toBeNull();
        $sync->handle($recipient, null, null);
        expect($manual->fresh()?->address)->toBe('manual@example.com');
    });
});

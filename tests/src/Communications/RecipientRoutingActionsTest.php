<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\ExtractionRaceDatabase;
use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Contracts\DestinationResolver;
use AIArmada\Communications\Features\Inbox\Actions\ManageRecipientInboxLifecycle;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Communications\Features\RecipientRouting\Actions\ManageRecipientRoutingLifecycle;
use AIArmada\Communications\Features\RecipientRouting\Actions\SaveRecipientDestination;
use AIArmada\Communications\Features\RecipientRouting\Actions\SaveRecipientPreference;
use AIArmada\Communications\Features\RecipientRouting\Actions\SyncSystemEmailDestination;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceData;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceKey;
use AIArmada\Communications\Platform\RecipientSnapshotRowGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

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

        $action->create($recipient, [
            'channel' => 'mail',
            'address' => 'older-verified@example.com',
            'verified_at' => now()->subDay(),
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

it('normalizes integer owner keys without accepting missing or foreign owner identity', function (): void {
    $recipient = User::factory()->create();
    $owner = new class extends Model
    {
        protected $keyType = 'int';

        public function getMorphClass(): string
        {
            return 'integer-owner';
        }
    };
    $owner->setRawAttributes(['id' => 42], true);
    $config = new OwnerScopeConfig(enabled: true);
    $guard = app(RecipientSnapshotRowGuard::class);
    $row = [
        'id' => (string) Str::uuid(),
        'recipient_type' => $recipient->getMorphClass(),
        'recipient_id' => $recipient->getKey(),
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => '42',
    ];

    OwnerContext::withOwner($owner, function () use ($guard, $recipient, $config, $row): void {
        expect($guard->matches($recipient, $row, $config))->toBeTrue()
            ->and($guard->matches($recipient, array_replace($row, ['owner_id' => 42]), $config))->toBeTrue()
            ->and($guard->matches($recipient, array_replace($row, ['owner_id' => null]), $config))->toBeFalse()
            ->and($guard->matches($recipient, array_replace($row, ['owner_id' => '43']), $config))->toBeFalse()
            ->and($guard->matches($recipient, array_replace($row, ['owner_type' => 'foreign']), $config))->toBeFalse();
    });

    OwnerContext::withOwner(null, function () use ($guard, $recipient, $config, $row): void {
        expect($guard->matches($recipient, $row, $config))->toBeFalse()
            ->and($guard->matches($recipient, array_replace($row, ['owner_type' => null, 'owner_id' => null]), $config))->toBeTrue();
    });
});

it('restores validated recipient snapshots under strict mass assignment without restoring routing credentials', function (): void {
    $recipient = User::factory()->create();
    $other = User::factory()->create();
    $previous = Model::preventsSilentlyDiscardingAttributes();
    Model::preventSilentlyDiscardingAttributes();

    try {
        OwnerContext::withOwner(null, function () use ($recipient, $other): void {
            $preference = app(SaveRecipientPreference::class)->upsert($recipient, new RecipientPreferenceKey, new RecipientPreferenceData(locale: 'ms'));
            $destination = app(SaveRecipientDestination::class)->create($recipient, [
                'channel' => 'email',
                'address' => 'private@example.test',
                'is_primary' => true,
            ]);
            $inbox = new NotificationInbox([
                'family' => 'system_announcement',
                'priority' => 'normal',
                'trigger' => 'manual_dispatch',
                'title' => 'Retained notification',
                'read_at' => now(),
            ]);
            $inbox->recipient()->associate($recipient);
            expect($inbox->save())->toBeTrue();

            $routing = app(ManageRecipientRoutingLifecycle::class);
            $inboxes = app(ManageRecipientInboxLifecycle::class);
            $snapshot = $routing->snapshot($recipient);
            $inboxSnapshot = $inboxes->snapshot($recipient);

            expect($snapshot->destinations)->toHaveCount(1)
                ->and($snapshot->destinations[0])->not->toHaveKeys(['address', 'external_id'])
                ->and($inboxSnapshot)->toHaveCount(1);

            $routing->detach($recipient);
            $inboxes->detach($recipient);
            expect($preference->fresh())->toBeNull()
                ->and($destination->fresh())->toBeNull()
                ->and($inbox->fresh())->toBeNull();

            $routing->restore($other, $snapshot);
            $inboxes->restore($other, $inboxSnapshot);
            expect($routing->snapshot($other)->basePreference)->toBeNull()
                ->and($routing->snapshot($other)->destinations)->toBeEmpty()
                ->and($inboxes->snapshot($other))->toBeEmpty();

            $routing->restore($recipient, $snapshot);
            $inboxes->restore($recipient, [...$inboxSnapshot, ...$inboxSnapshot]);
            $routing->restore($recipient, $snapshot);
            $inboxes->restore($recipient, $inboxSnapshot);

            expect($preference->fresh()?->locale)->toBe('ms')
                ->and($destination->fresh()?->recipient_id)->toBe($recipient->getKey())
                ->and($destination->fresh()?->address)->toBeNull()
                ->and($destination->fresh()?->external_id)->toBeNull()
                ->and($inbox->fresh()?->recipient_id)->toBe($recipient->getKey())
                ->and($inbox->fresh()?->title)->toBe('Retained notification')
                ->and($inbox->fresh()?->read_at)->not->toBeNull()
                ->and($routing->snapshot($recipient)->destinations)->toHaveCount(1)
                ->and($inboxes->snapshot($recipient))->toHaveCount(1);
        });
    } finally {
        Model::preventSilentlyDiscardingAttributes($previous);
    }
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

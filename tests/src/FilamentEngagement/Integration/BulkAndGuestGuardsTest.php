<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Enums\FollowStatus;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Actions\BookmarkAction;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Actions\FollowAction;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Actions\ReactAction;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Actions\RemoveBookmarkAction;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Actions\RespondAction;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Actions\UnfollowAction;
use AIArmada\FilamentEngagement\Features\Reminders\EntryPoints\Filament\Actions\SetReminderAction;
use AIArmada\FilamentEngagement\Features\Subscriptions\EntryPoints\Filament\Actions\SubscribeAction;
use AIArmada\FilamentEngagement\Support\ActionRecordResolver;
use AIArmada\FilamentEngagement\Support\AuthenticatedUser;
use AIArmada\FilamentEngagement\Support\BulkRecordProcessor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;

function engagementGuards_createFollow(User $follower, User $followable): Follow
{
    return OwnerContext::withOwner($follower, static fn (): Follow => Follow::query()->create([
        'follower_type' => $follower->getMorphClass(),
        'follower_id' => $follower->getKey(),
        'followable_type' => $followable->getMorphClass(),
        'followable_id' => $followable->getKey(),
        'status' => FollowStatus::Active,
    ]));
}

it('rejects guest callers across every reusable action', function (): void {
    $actor = User::query()->create([
        'name' => 'Guest Guard Actor',
        'email' => 'engagement-guest-actor@example.com',
        'password' => 'secret',
    ]);
    $subject = User::query()->create([
        'name' => 'Guest Guard Subject',
        'email' => 'engagement-guest-subject@example.com',
        'password' => 'secret',
    ]);

    $record = engagementGuards_createFollow($actor, $subject);

    $actions = [
        BookmarkAction::class,
        FollowAction::class,
        ReactAction::class,
        RemoveBookmarkAction::class,
        RespondAction::class,
        SetReminderAction::class,
        SubscribeAction::class,
        UnfollowAction::class,
    ];

    OwnerContext::withOwner($actor, function () use ($actions, $record): void {
        foreach ($actions as $actionClass) {
            $callback = $actionClass::make()->getActionFunction();

            expect($callback)->not->toBeNull();

            $arguments = in_array($actionClass, [
                ReactAction::class,
                RespondAction::class,
                SetReminderAction::class,
            ], true) ? [[], $record] : [null, $record];

            expect(fn (): mixed => $callback(...$arguments))
                ->toThrow(AuthenticationException::class);
        }
    });
});

it('resolves the signed-in user for action callers', function (): void {
    $user = new class extends User implements CanInteract
    {
        public function interactionDisplayName(): string
        {
            return 'Signed In Actor';
        }

        public function interactionNotificationRoute(?string $channel = null): mixed
        {
            return null;
        }
    };

    $this->actingAs($user);

    expect(AuthenticatedUser::resolve())->toBe($user)
        ->and(AuthenticatedUser::resolveActor())->toBe($user)
        ->and(ActionRecordResolver::requireCapability($user, CanInteract::class))->toBe($user);
});

it('authenticates non-interacting panel users without granting personal actor capability', function (): void {
    $user = new User;
    $this->actingAs($user);

    expect(AuthenticatedUser::resolve())->toBe($user)
        ->and(fn () => AuthenticatedUser::resolveActor())->toThrow(AuthorizationException::class);
});

it('rejects personal actions by signed-in users without actor capability', function (): void {
    $actor = User::query()->create([
        'name' => 'Non-Interacting Admin',
        'email' => 'engagement-non-interacting-admin@example.com',
        'password' => 'secret',
    ]);
    $subject = User::query()->create([
        'name' => 'Non-Interacting Subject',
        'email' => 'engagement-non-interacting-subject@example.com',
        'password' => 'secret',
    ]);
    $record = engagementGuards_createFollow($actor, $subject);
    $this->actingAs($actor);

    OwnerContext::withOwner($actor, function () use ($record): void {
        $callback = FollowAction::make()->getActionFunction();

        expect(fn () => $callback(null, $record))->toThrow(AuthorizationException::class);
    });
});

it('rejects missing or unsupported engagement participants', function (): void {
    expect(fn () => ActionRecordResolver::requireCapability(null, CanInteract::class))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => ActionRecordResolver::requireCapability(new User, CanInteract::class))
        ->toThrow(AuthorizationException::class);
});

it('processes bulk selections in bounded chunks without dropping rows', function (): void {
    $actor = User::query()->create([
        'name' => 'Bulk Actor',
        'email' => 'engagement-bulk-actor@example.com',
        'password' => 'secret',
    ]);

    $records = [];
    for ($i = 0; $i < 5; $i++) {
        $subject = User::query()->create([
            'name' => "Bulk Subject {$i}",
            'email' => "engagement-bulk-subject-{$i}@example.com",
            'password' => 'secret',
        ]);
        $records[] = engagementGuards_createFollow($actor, $subject);
    }

    $processed = [];

    OwnerContext::withOwner($actor, function () use ($records, &$processed): void {
        BulkRecordProcessor::eachInChunks(
            $records,
            Follow::class,
            function (Follow $record) use (&$processed): void {
                $processed[] = (string) $record->getKey();
            },
            2,
        );
    });

    $expected = collect($records)->map(static fn (Follow $record): string => (string) $record->getKey())->sort()->values()->all();

    expect(collect($processed)->sort()->values()->all())->toBe($expected);
});

it('ignores an empty bulk selection', function (): void {
    $calls = 0;

    BulkRecordProcessor::eachInChunks([], Follow::class, function () use (&$calls): void {
        $calls++;
    });

    expect($calls)->toBe(0);
});

it('fails closed when a selected row leaves the owner scope', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Bulk Owner A',
        'email' => 'engagement-bulk-a@example.com',
        'password' => 'secret',
    ]);
    $ownerB = User::query()->create([
        'name' => 'Bulk Owner B',
        'email' => 'engagement-bulk-b@example.com',
        'password' => 'secret',
    ]);

    $foreign = engagementGuards_createFollow($ownerB, $ownerA);

    OwnerContext::withOwner($ownerA, static function () use ($foreign): void {
        BulkRecordProcessor::eachInChunks(
            [$foreign],
            Follow::class,
            static function (): void {},
        );
    });
})->throws(AuthorizationException::class);

it('rejects wrong-model and unsaved bulk records before any mutation', function (): void {
    $actor = User::factory()->create();
    $subject = User::factory()->create();
    $record = engagementGuards_createFollow($actor, $subject);
    $mutation = static function (): void {
        throw new RuntimeException('Unexpected mutation.');
    };

    OwnerContext::withOwner($actor, function () use ($record, $actor, $mutation): void {
        expect(fn () => BulkRecordProcessor::eachInChunks([$record, new Follow], Follow::class, $mutation))
            ->toThrow(AuthorizationException::class)
            ->and(fn () => BulkRecordProcessor::eachInChunks([$record, $actor], Follow::class, $mutation))
            ->toThrow(AuthorizationException::class);
    });
});

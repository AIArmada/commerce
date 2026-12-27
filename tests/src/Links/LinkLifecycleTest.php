<?php

declare(strict_types=1);

use AIArmada\Links\Actions\CreateLink;
use AIArmada\Links\Actions\DeactivateLink;
use AIArmada\Links\Actions\ReactivateLink;
use AIArmada\Links\Actions\RecordLinkClick;
use AIArmada\Links\Events\LinkClickLimitReached;
use AIArmada\Links\Events\LinkClickRecorded;
use AIArmada\Links\Exceptions\LinkUnavailableException;
use AIArmada\Links\Models\Link;
use AIArmada\Links\Models\LinkClick;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

const LINKS_LIFECYCLE_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';

test('links with exhausted click limits return gone and fire an event', function (): void {
    Event::fake([LinkClickLimitReached::class]);

    $link = CreateLink::run([
        'name' => 'Limited',
        'slug' => 'limited-link',
        'destination_url' => 'https://merchant.example/limited',
        'max_clicks' => 1,
    ]);

    RecordLinkClick::run($link, ['user_agent' => LINKS_LIFECYCLE_UA]);

    expect($link->refresh()->human_clicks)->toBe(1);

    $this->get('/go/limited-link')->assertGone();

    Event::assertDispatched(LinkClickLimitReached::class);
});

test('deactivated links return gone until reactivated', function (): void {
    $link = CreateLink::run([
        'name' => 'Toggled',
        'slug' => 'toggled-link',
        'destination_url' => 'https://merchant.example/toggled',
    ]);

    DeactivateLink::run($link);

    $this->get('/go/toggled-link')->assertGone();

    ReactivateLink::run($link);

    $this->get('/go/toggled-link')->assertRedirect('https://merchant.example/toggled');
});

test('prune command deletes only old clicks', function (): void {
    $link = CreateLink::run([
        'name' => 'Prunable',
        'slug' => 'prunable-link',
        'destination_url' => 'https://merchant.example/prunable',
    ]);

    $old = LinkClick::query()->create([
        'link_id' => $link->id,
        'occurred_at' => CarbonImmutable::now()->subDays(400),
        'owner_type' => $link->owner_type,
        'owner_id' => $link->owner_id,
    ]);

    $recent = LinkClick::query()->create([
        'link_id' => $link->id,
        'occurred_at' => CarbonImmutable::now(),
        'owner_type' => $link->owner_type,
        'owner_id' => $link->owner_id,
    ]);

    $this->artisan('links:prune-clicks')->assertExitCode(0);

    expect(LinkClick::query()->whereKey($old->id)->exists())->toBeFalse()
        ->and(LinkClick::query()->pluck('id')->all())->toBe([$recent->id]);
});

test('recording clicks from stale link instances preserves counters and first click', function (): void {
    $link = CreateLink::run([
        'name' => 'Concurrent clicks',
        'slug' => 'stale-click-link',
        'destination_url' => 'https://merchant.example/stale',
    ]);

    $stale = Link::query()->findOrFail($link->id);

    $first = RecordLinkClick::run($link, ['user_agent' => LINKS_LIFECYCLE_UA]);
    RecordLinkClick::run($stale, ['user_agent' => LINKS_LIFECYCLE_UA]);

    $link->refresh();

    expect($link->total_clicks)->toBe(2)
        ->and($link->human_clicks)->toBe(2)
        ->and($link->first_clicked_at->equalTo($first->occurred_at))->toBeTrue()
        ->and(LinkClick::query()->where('link_id', $link->id)->count())->toBe(2);
});

test('stale link instances cannot exceed the click limit', function (): void {
    $link = CreateLink::run([
        'name' => 'Limited stale link',
        'slug' => 'limited-stale-link',
        'destination_url' => 'https://merchant.example/limited',
        'max_clicks' => 1,
    ]);

    $stale = $link->fresh();
    RecordLinkClick::run($link, ['user_agent' => LINKS_LIFECYCLE_UA]);

    expect(fn () => RecordLinkClick::run($stale, ['user_agent' => LINKS_LIFECYCLE_UA]))
        ->toThrow(LinkUnavailableException::class);
    expect($link->fresh()->human_clicks)->toBe(1)
        ->and(LinkClick::query()->where('link_id', $link->id)->count())->toBe(1);
});

test('rolls back clicks when their counters cannot be persisted', function (): void {
    $link = CreateLink::run([
        'name' => 'Vetoed counter',
        'slug' => 'veto-counter',
        'destination_url' => 'https://merchant.example/veto',
        'max_clicks' => 1,
    ]);

    Link::saving(static fn (): bool => false);

    expect(fn () => RecordLinkClick::run($link, ['user_agent' => LINKS_LIFECYCLE_UA]))
        ->toThrow(RuntimeException::class, 'Link click counter persistence was cancelled.')
        ->and($link->fresh()->total_clicks)->toBe(0)
        ->and(LinkClick::query()->where('link_id', $link->id)->count())->toBe(0);
});

test('dispatches click recorded events after commit and increments uncapped links atomically', function (): void {
    $link = CreateLink::run([
        'name' => 'Uncapped click link',
        'slug' => 'uncapped-click-link',
        'destination_url' => 'https://merchant.example/uncapped',
    ]);
    $transactionLevels = [];
    $baselineTransactionLevel = DB::transactionLevel();

    Event::listen(LinkClickRecorded::class, static function () use (&$transactionLevels): void {
        $transactionLevels[] = DB::transactionLevel();
    });

    RecordLinkClick::run($link, ['user_agent' => LINKS_LIFECYCLE_UA]);
    RecordLinkClick::run($link, ['user_agent' => LINKS_LIFECYCLE_UA]);
    $fresh = $link->fresh();

    expect($transactionLevels)->toHaveCount(2)
        ->and($transactionLevels[0])->toBe($baselineTransactionLevel)
        ->and($fresh->total_clicks)->toBe(2)
        ->and($fresh->human_clicks)->toBe(2)
        ->and($fresh->first_clicked_at)->not->toBeNull()
        ->and($fresh->last_clicked_at)->not->toBeNull();
});

test('bot-inclusive limits do not inflate the canonical human click total', function (): void {
    config(['links.features.tracking.bots.record' => true, 'links.features.tracking.bots.count' => true]);
    $link = CreateLink::run([
        'name' => 'Bot-inclusive limit',
        'destination_url' => 'https://merchant.example/limited',
        'max_clicks' => 2,
    ]);

    RecordLinkClick::run($link, ['user_agent' => LINKS_LIFECYCLE_UA]);
    RecordLinkClick::run($link, ['user_agent' => 'Googlebot/2.1 (+http://www.google.com/bot.html)']);

    expect($link->fresh()->total_clicks)->toBe(2)
        ->and($link->fresh()->human_clicks)->toBe(1)
        ->and($link->fresh()->counted_clicks)->toBe(2)
        ->and($link->fresh()->hasReachedClickLimit())->toBeTrue();
});

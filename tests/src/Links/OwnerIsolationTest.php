<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Links\Actions\CreateLink;
use AIArmada\Links\Actions\DeactivateLink;
use AIArmada\Links\Actions\DeleteLink;
use AIArmada\Links\Actions\DeleteLinkForSubject;
use AIArmada\Links\Actions\DetachLinkSubject;
use AIArmada\Links\Actions\ReactivateLink;
use AIArmada\Links\Actions\RecordLinkClick;
use AIArmada\Links\Actions\UpdateLink;
use AIArmada\Links\Contracts\FallbackRedirectGateInterface;
use AIArmada\Links\Contracts\LinkGateInterface;
use AIArmada\Links\Data\LinkGateContext;
use AIArmada\Links\Models\Link;
use AIArmada\Links\Models\LinkClick;
use AIArmada\Links\Persistence\DeleteLockedLink;
use AIArmada\Links\Persistence\LockOwnedLink;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

test('link reads are isolated between owners', function (): void {
    $ownerA = User::create(['name' => 'Owner A', 'email' => 'owner-a-' . uniqid() . '@example.com', 'password' => 'secret']);
    $ownerB = User::create(['name' => 'Owner B', 'email' => 'owner-b-' . uniqid() . '@example.com', 'password' => 'secret']);

    $link = OwnerContext::withOwner($ownerA, fn () => CreateLink::run([
        'name' => 'Owner A link',
        'slug' => 'owner-a-link',
        'destination_url' => 'https://merchant.example/a',
    ]));

    $click = OwnerContext::withOwner($ownerA, fn () => RecordLinkClick::run($link));

    OwnerContext::withOwner($ownerB, function (): void {
        expect(Link::query()->count())->toBe(0);
        expect(LinkClick::query()->count())->toBe(0);
    });

    OwnerContext::withOwner($ownerA, function () use ($link, $click): void {
        expect(Link::query()->pluck('id')->all())->toBe([$link->id])
            ->and(LinkClick::query()->pluck('id')->all())->toBe([$click->id]);
    });
});

test('public redirects work without owner context and keep the link owner on clicks', function (): void {
    $owner = User::create(['name' => 'Link Owner', 'email' => 'link-owner-' . uniqid() . '@example.com', 'password' => 'secret']);

    $link = OwnerContext::withOwner($owner, fn () => CreateLink::run([
        'name' => 'Public link',
        'slug' => 'public-link',
        'destination_url' => 'https://merchant.example/public',
    ]));

    OwnerContext::withOwner(null, function (): void {
        $this->get('/go/public-link')->assertRedirect('https://merchant.example/public');
    });

    $click = LinkClick::query()->withoutOwnerScope()->first();

    expect($click)->not->toBeNull();
    expect($click->owner_type)->toBe($link->owner_type);
    expect($click->owner_id)->toBe($link->owner_id);
});

test('link management re-resolves supplied models under the current owner', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $subjectId = (string) Str::uuid();

    $link = OwnerContext::withOwner($ownerA, fn () => CreateLink::run([
        'name' => 'Owner A',
        'slug' => 'owner-a-mutation',
        'destination_url' => 'https://merchant.example/a',
        'subject_type' => 'offer-link',
        'subject_id' => $subjectId,
        'parameters' => ['offer' => 'original'],
    ]));

    OwnerContext::withOwner($ownerB, function () use ($link, $subjectId): void {
        expect(fn () => UpdateLink::run($link, ['name' => 'Forged']))
            ->toThrow(ModelNotFoundException::class)
            ->and(fn () => DetachLinkSubject::run($link, 'offer-link', $subjectId))->toThrow(ModelNotFoundException::class)
            ->and(fn () => DeactivateLink::run($link))->toThrow(ModelNotFoundException::class)
            ->and(fn () => app(DeleteLink::class)->handle($link))->toThrow(ModelNotFoundException::class);
    });

    OwnerContext::withOwner($ownerA, function () use ($link, $subjectId): void {
        $fresh = $link->fresh();

        expect($fresh->name)->toBe('Owner A')
            ->and($fresh->deactivated_at)->toBeNull()
            ->and($fresh->subject_type)->toBe('offer-link')
            ->and($fresh->subject_id)->toBe($subjectId)
            ->and($fresh->parameters)->toBe(['offer' => 'original']);
    });
});

test('public redirects refuse links whose owner no longer exists', function (): void {
    $owner = User::factory()->create();
    $link = OwnerContext::withOwner($owner, fn () => CreateLink::run([
        'name' => 'Orphaned link',
        'slug' => 'orphaned-owner-link',
        'destination_url' => 'https://merchant.example/orphaned',
    ]));
    $owner->delete();

    $this->get('/go/' . $link->slug)->assertGone();

    expect(LinkClick::query()->withoutOwnerScope()->where('link_id', $link->id)->count())->toBe(0);
});

test('subject cascade deletion is owner-safe across tenant, global, and absent contexts', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $subjectId = (string) Str::uuid();

    $link = OwnerContext::withOwner($ownerA, fn () => CreateLink::run([
        'name' => 'Subject cascade',
        'destination_url' => 'https://merchant.example/subject-cascade',
        'subject_type' => 'offer-link',
        'subject_id' => $subjectId,
    ]));

    app(RecordLinkClick::class)->handle($link);
    $delete = app(DeleteLinkForSubject::class);

    OwnerContext::withOwner($ownerB, function () use ($delete, $link, $subjectId): void {
        expect($delete->handle((string) $link->getKey(), 'offer-link', $subjectId))->toBeTrue();
    });

    OwnerContext::withOwner(null, function () use ($delete, $link, $subjectId): void {
        expect($delete->handle((string) $link->getKey(), 'offer-link', $subjectId))->toBeTrue();
    });

    expect(Link::query()->withoutOwnerScope()->whereKey($link->getKey())->exists())->toBeTrue()
        ->and(LinkClick::query()->withoutOwnerScope()->where('link_id', $link->getKey())->exists())->toBeTrue();

    OwnerContext::withOwner($ownerA, function () use ($delete, $link, $subjectId): void {
        expect($delete->handle((string) Str::uuid(), 'offer-link', $subjectId))->toBeTrue()
            ->and($delete->handle((string) $link->getKey(), 'offer-link', (string) Str::uuid()))->toBeFalse()
            ->and($delete->handle((string) $link->getKey(), 'offer-link', $subjectId))->toBeTrue();
    });

    expect(Link::query()->withoutOwnerScope()->whereKey($link->getKey())->exists())->toBeFalse()
        ->and(LinkClick::query()->withoutOwnerScope()->where('link_id', $link->getKey())->exists())->toBeFalse();

    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    expect(fn () => $delete->handle((string) $link->getKey(), 'offer-link', $subjectId))
        ->toThrow(NoCurrentOwnerException::class);
});

test('subject cascade deletion never widens to global links when include-global is enabled', function (): void {
    config(['links.owner.include_global' => true]);

    $owner = User::factory()->create();
    $subjectId = (string) Str::uuid();
    $link = OwnerContext::withOwner(null, fn () => CreateLink::run([
        'name' => 'Global subject cascade',
        'destination_url' => 'https://merchant.example/global-subject-cascade',
        'subject_type' => 'offer-link',
        'subject_id' => $subjectId,
    ]));

    $delete = app(DeleteLinkForSubject::class);

    OwnerContext::withOwner($owner, function () use ($delete, $link, $subjectId): void {
        expect($delete->handle((string) $link->getKey(), 'offer-link', $subjectId))->toBeTrue();
    });

    expect(Link::query()->withoutOwnerScope()->whereKey($link->getKey())->exists())->toBeTrue();

    OwnerContext::withOwner(null, function () use ($delete, $link, $subjectId): void {
        expect($delete->handle((string) $link->getKey(), 'offer-link', $subjectId))->toBeTrue();
    });

    expect(Link::query()->withoutOwnerScope()->whereKey($link->getKey())->exists())->toBeFalse();
});

test('tenant owners cannot detach global links even when include-global is enabled', function (): void {
    config(['links.owner.include_global' => true]);

    $owner = User::factory()->create();
    $subjectId = (string) Str::uuid();
    $link = OwnerContext::withOwner(null, fn () => CreateLink::run([
        'name' => 'Global link',
        'destination_url' => 'https://merchant.example/global',
        'subject_type' => 'offer-link',
        'subject_id' => $subjectId,
        'parameters' => ['offer' => 'original'],
    ]));

    OwnerContext::withOwner($owner, function () use ($link, $subjectId): void {
        expect(Link::query()->whereKey($link->getKey())->exists())->toBeTrue()
            ->and(fn () => DetachLinkSubject::run($link, 'offer-link', $subjectId))
            ->toThrow(ModelNotFoundException::class);
    });

    OwnerContext::withOwner(null, function () use ($link, $subjectId): void {
        $fresh = $link->fresh();

        expect($fresh->owner_type)->toBeNull()
            ->and($fresh->owner_id)->toBeNull()
            ->and($fresh->subject_type)->toBe('offer-link')
            ->and($fresh->subject_id)->toBe($subjectId)
            ->and($fresh->parameters)->toBe(['offer' => 'original']);
    });
});

test('public redirect policy and fallback execute under the link owner', function (): void {
    $owner = User::factory()->create();
    $visitor = User::factory()->create();
    $link = OwnerContext::withOwner($owner, fn () => CreateLink::run([
        'name' => 'Owner policy',
        'slug' => 'owner-policy-link',
        'destination_url' => 'https://merchant.example/offer',
    ]));

    $gate = Mockery::mock(LinkGateInterface::class, FallbackRedirectGateInterface::class);
    $gate->shouldReceive('blockedReason')->once()->andReturnUsing(function (LinkGateContext $context) use ($owner, $link): string {
        expect(OwnerContext::resolve()?->getKey())->toBe($owner->getKey())
            ->and($context->id)->toBe($link->id);

        return 'offer_inactive';
    });
    $gate->shouldReceive('fallbackUrl')->once()->andReturnUsing(function () use ($owner): string {
        expect(OwnerContext::resolve()?->getKey())->toBe($owner->getKey());

        return 'https://merchant.example/fallback';
    });
    app()->instance(LinkGateInterface::class, $gate);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($visitor));

    $this->get('/go/' . $link->slug)->assertRedirect('https://merchant.example/fallback');

    expect(OwnerContext::resolve()?->getKey())->toBe($visitor->getKey());

    expect(LinkClick::query()->withoutOwnerScope()->where('link_id', $link->id)->count())->toBe(0);
});

test('orphaned blocked links cannot invoke a consumer fallback', function (): void {
    $owner = User::factory()->create();
    $link = OwnerContext::withOwner($owner, fn () => CreateLink::run([
        'name' => 'Orphaned blocked link',
        'slug' => 'orphaned-blocked-link',
        'destination_url' => 'https://merchant.example/offer',
    ]));
    Link::query()->withoutOwnerScope()->whereKey($link->id)->update(['deactivated_at' => now()]);
    $owner->delete();

    $gate = Mockery::mock(LinkGateInterface::class, FallbackRedirectGateInterface::class);
    $gate->shouldNotReceive('blockedReason');
    $gate->shouldNotReceive('fallbackUrl');
    app()->instance(LinkGateInterface::class, $gate);

    $this->get('/go/' . $link->slug)->assertGone();

    expect(LinkClick::query()->withoutOwnerScope()->where('link_id', $link->id)->count())->toBe(0);
});

test('explicit link action dependencies recheck the current owner on every operation', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $subjectId = (string) Str::uuid();
    $link = OwnerContext::withOwner($ownerA, fn () => CreateLink::run([
        'name' => 'Injected actions',
        'destination_url' => 'https://merchant.example/injected',
        'subject_type' => 'offer-link',
        'subject_id' => $subjectId,
    ]));

    $lock = new LockOwnedLink;
    $update = new UpdateLink($lock);
    $deactivate = new DeactivateLink($lock);
    $reactivate = new ReactivateLink($lock);
    $detach = new DetachLinkSubject($lock);
    $delete = new DeleteLinkForSubject(new DeleteLockedLink);

    OwnerContext::withOwner($ownerA, function () use ($link, $deactivate): void {
        $deactivate->handle($link);
        expect($link->deactivated_at)->not->toBeNull();
    });

    OwnerContext::withOwner($ownerB, function () use ($link, $subjectId, $update, $deactivate, $reactivate, $detach, $delete): void {
        expect(fn () => $update->handle($link, ['name' => 'Forged']))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $deactivate->handle($link))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $reactivate->handle($link))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $detach->handle($link, 'offer-link', $subjectId))->toThrow(ModelNotFoundException::class)
            ->and($delete->handle((string) $link->getKey(), 'offer-link', $subjectId))->toBeTrue();
    });

    OwnerContext::withOwner($ownerA, function () use ($link, $subjectId, $update, $reactivate, $delete): void {
        expect($link->fresh()->name)->toBe('Injected actions')
            ->and($link->fresh()->deactivated_at)->not->toBeNull()
            ->and($link->fresh()->subject_id)->toBe($subjectId);

        $reactivate->handle($link);
        $update->handle($link, ['name' => 'Updated']);

        expect($link->fresh()->deactivated_at)->toBeNull()
            ->and($link->fresh()->name)->toBe('Updated')
            ->and($delete->handle((string) $link->getKey(), 'offer-link', $subjectId))->toBeTrue()
            ->and(Link::query()->whereKey($link->getKey())->exists())->toBeFalse();
    });
});

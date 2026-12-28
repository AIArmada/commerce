<?php

declare(strict_types=1);

use AIArmada\Links\Actions\CreateLink;
use AIArmada\Links\Actions\DeactivateLink;
use AIArmada\Links\Actions\DeleteLink;
use AIArmada\Links\Actions\DetachLinkSubject;
use AIArmada\Links\Actions\ReactivateLink;
use AIArmada\Links\Actions\RecordLinkClick;
use AIArmada\Links\Actions\UpdateLink;
use AIArmada\Links\Events\LinkCreated;
use AIArmada\Links\Events\LinkDeactivated;
use AIArmada\Links\Events\LinkReactivated;
use AIArmada\Links\Events\LinkUpdated;
use AIArmada\Links\Models\Link;
use AIArmada\Links\Models\LinkClick;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

test('creates a link with an auto-generated slug', function (): void {
    Event::fake([LinkCreated::class]);

    $link = CreateLink::run([
        'name' => 'Camera deal',
        'destination_url' => 'https://merchant.example/camera',
    ]);

    expect($link->slug)->toBeString()->toHaveLength(7);
    expect($link->total_clicks)->toBe(0);
    expect($link->cloakedUrl())->toContain('/go/' . $link->slug);
    Event::assertDispatched(LinkCreated::class);
});

test('creates a link with a custom slug', function (): void {
    $link = CreateLink::run([
        'name' => 'Camera deal',
        'slug' => 'camera-deal',
        'destination_url' => 'https://merchant.example/camera',
        'utm_defaults' => ['utm_source' => 'newsletter'],
    ]);

    expect($link->slug)->toBe('camera-deal');
    expect($link->utm_defaults)->toBe(['utm_source' => 'newsletter']);
});

test('rejects duplicate slugs', function (): void {
    CreateLink::run([
        'name' => 'First',
        'slug' => 'dupe-slug',
        'destination_url' => 'https://merchant.example/a',
    ]);

    CreateLink::run([
        'name' => 'Second',
        'slug' => 'dupe-slug',
        'destination_url' => 'https://merchant.example/b',
    ]);
})->throws(ValidationException::class);

test('rejects non-ascii slugs', function (): void {
    expect(fn () => CreateLink::run([
        'name' => 'Cafe',
        'slug' => 'café',
        'destination_url' => 'https://merchant.example/cafe',
    ]))->toThrow(ValidationException::class);
});

test('trims and normalizes allowed hosts', function (): void {
    config()->set('links.features.security.allowed_hosts', ['merchant.example', ' Partner.Example ']);

    $link = CreateLink::run([
        'name' => 'Padded host',
        'destination_url' => 'https://partner.example/ok',
    ]);

    expect($link->destination_url)->toBe('https://partner.example/ok');
});

test('rejects reserved slugs', function (): void {
    CreateLink::run([
        'name' => 'Admin',
        'slug' => 'admin',
        'destination_url' => 'https://merchant.example/admin',
    ]);
})->throws(ValidationException::class);

test('rejects non-https destinations by default', function (): void {
    CreateLink::run([
        'name' => 'Insecure',
        'destination_url' => 'http://merchant.example/insecure',
    ]);
})->throws(ValidationException::class);

test('rejects destinations with credentials and enforces allowed hosts', function (): void {
    expect(fn () => CreateLink::run([
        'name' => 'Creds',
        'destination_url' => 'https://user:pass@merchant.example/',
    ]))->toThrow(ValidationException::class);

    config()->set('links.features.security.allowed_hosts', ['merchant.example']);

    expect(fn () => CreateLink::run([
        'name' => 'Other host',
        'destination_url' => 'https://other.example/',
    ]))->toThrow(ValidationException::class);

    $link = CreateLink::run([
        'name' => 'Allowed host',
        'destination_url' => 'https://merchant.example/ok',
    ]);

    expect($link->destination_url)->toBe('https://merchant.example/ok');
});

test('rejects unknown utm default keys', function (): void {
    CreateLink::run([
        'name' => 'Bad UTM',
        'destination_url' => 'https://merchant.example/',
        'utm_defaults' => ['utm_source' => 'news', 'made_up' => 'x'],
    ]);
})->throws(ValidationException::class);

test('updates a link and fires an event', function (): void {
    Event::fake([LinkUpdated::class]);

    $link = CreateLink::run([
        'name' => 'Old name',
        'slug' => 'updatable-link',
        'destination_url' => 'https://merchant.example/old',
    ]);

    $updated = UpdateLink::run($link, [
        'name' => 'New name',
        'destination_url' => 'https://merchant.example/new',
    ]);

    expect($updated->name)->toBe('New name');
    expect($updated->slug)->toBe('updatable-link');
    Event::assertDispatched(LinkUpdated::class);
});

test('clearing the slug on update keeps the current slug', function (): void {
    $link = CreateLink::run([
        'name' => 'Keep slug',
        'slug' => 'keep-my-slug',
        'destination_url' => 'https://merchant.example/keep',
    ]);

    $updated = UpdateLink::run($link, ['slug' => null]);

    expect($updated->slug)->toBe('keep-my-slug');

    $updated = UpdateLink::run($updated, ['slug' => 'new-slug-value']);

    expect($updated->slug)->toBe('new-slug-value');
});

test('deactivation and reactivation are idempotent', function (): void {
    $link = CreateLink::run([
        'name' => 'Toggle',
        'destination_url' => 'https://merchant.example/toggle',
    ]);

    Event::fake([LinkDeactivated::class, LinkReactivated::class]);

    DeactivateLink::run($link);
    DeactivateLink::run($link->refresh());

    Event::assertDispatched(LinkDeactivated::class, 1);
    expect($link->refresh()->deactivated_at)->not->toBeNull();

    ReactivateLink::run($link);
    ReactivateLink::run($link->refresh());

    Event::assertDispatched(LinkReactivated::class, 1);
    expect($link->refresh()->deactivated_at)->toBeNull();
});

test('deleting a tracked link removes its clicks without affecting other links', function (): void {
    $link = CreateLink::run(['name' => 'Delete', 'destination_url' => 'https://merchant.example/delete']);
    $other = CreateLink::run(['name' => 'Keep', 'destination_url' => 'https://merchant.example/keep']);
    RecordLinkClick::run($link);
    RecordLinkClick::run($other);

    expect(app(DeleteLink::class)->handle($link))->toBeTrue()
        ->and(LinkClick::query()->withoutOwnerScope()->where('link_id', $link->id)->exists())->toBeFalse()
        ->and(LinkClick::query()->withoutOwnerScope()->where('link_id', $other->id)->exists())->toBeTrue();
});

test('deleting a tracked link model removes its clicks without a database cascade', function (): void {
    $link = CreateLink::run(['name' => 'Model delete', 'destination_url' => 'https://merchant.example/model-delete']);
    RecordLinkClick::run($link);

    expect(LinkClick::query()->where('link_id', $link->id)->exists())->toBeTrue();

    $link->delete();

    expect(LinkClick::query()->withoutOwnerScope()->where('link_id', $link->id)->exists())->toBeFalse();
});

test('canceling a tracked link model delete preserves its clicks', function (): void {
    $link = CreateLink::run(['name' => 'Keep clicks', 'destination_url' => 'https://merchant.example/keep-clicks']);
    RecordLinkClick::run($link);
    Link::deleting(static fn (): bool => false);

    expect($link->delete())->toBeFalse()
        ->and(LinkClick::query()->where('link_id', $link->id)->exists())->toBeTrue();
});

test('updating a tracked link cannot rewrite its subject identity', function (): void {
    $subjectId = (string) Str::uuid();

    $link = CreateLink::run([
        'name' => 'Frozen subject',
        'destination_url' => 'https://merchant.example/frozen-subject',
        'subject_type' => 'offer-link',
        'subject_id' => $subjectId,
    ]);

    expect(fn () => UpdateLink::run($link, ['subject_id' => (string) Str::uuid()]))
        ->toThrow(ValidationException::class);

    expect($link->fresh()->subject_id)->toBe($subjectId);
});

test('detaches only the expected subject without changing a published redirect', function (): void {
    Event::fake([LinkUpdated::class]);

    $subjectId = (string) Str::uuid();
    $link = CreateLink::run([
        'name' => 'Personal share',
        'destination_url' => 'https://merchant.example/public',
        'subject_type' => 'share-link',
        'subject_id' => $subjectId,
        'parameters' => ['share' => 'private-token'],
        'utm_defaults' => ['utm_source' => 'personal'],
    ]);

    expect(fn () => DetachLinkSubject::run($link, 'share-link', (string) Str::uuid()))
        ->toThrow(ValidationException::class)
        ->and(fn () => DetachLinkSubject::run($link, 'other-type', $subjectId))->toThrow(ValidationException::class)
        ->and(fn () => DetachLinkSubject::run($link, '', $subjectId))->toThrow(ValidationException::class)
        ->and(fn () => DetachLinkSubject::run($link, 'share-link', ''))->toThrow(ValidationException::class);
    expect($link->fresh()->subject_id)->toBe($subjectId);
    Event::assertNotDispatched(LinkUpdated::class);

    $slug = $link->slug;

    $detached = DetachLinkSubject::run($link, 'share-link', $subjectId);

    expect($detached->subject_type)->toBe('share-link')
        ->and($detached->subject_id)->toBeNull()
        ->and($detached->name)->toBe('Detached link redirect')
        ->and($detached->slug)->toBe($slug)
        ->and($detached->destination_url)->toBe('https://merchant.example/public')
        ->and($detached->parameters)->toBe([])
        ->and($detached->utm_defaults)->toBe([]);

    expect($link->getAttributes())->toBe($detached->getAttributes())
        ->and($link->isDirty())->toBeFalse();
    Event::assertDispatched(LinkUpdated::class, fn (LinkUpdated $event): bool => $event->link->is($detached) && $event->link->subject_id === null);

    expect(fn () => DetachLinkSubject::run($link, 'share-link', $subjectId))->toThrow(ValidationException::class)
        ->and(fn () => UpdateLink::run($detached, ['subject_id' => $subjectId]))->toThrow(ValidationException::class)
        ->and(fn () => UpdateLink::run($detached, ['subject_type' => 'other-type']))->toThrow(ValidationException::class);
    Event::assertDispatched(LinkUpdated::class, 1);

    $this->get('/go/' . $slug)->assertRedirect('https://merchant.example/public');

    $click = LinkClick::query()->withoutOwnerScope()->where('link_id', $link->getKey())->sole();

    expect($click->subject_type)->toBe('share-link')
        ->and($click->subject_id)->toBeNull()
        ->and($click->utm_source)->toBeNull();
});

test('cancelled link writes do not report success or dispatch lifecycle events', function (): void {
    $active = CreateLink::run(['name' => 'Active', 'slug' => 'veto-active', 'destination_url' => 'https://merchant.example/active']);
    $inactive = CreateLink::run(['name' => 'Inactive', 'slug' => 'veto-inactive', 'destination_url' => 'https://merchant.example/inactive']);
    DeactivateLink::run($inactive);

    Event::fake([LinkCreated::class, LinkUpdated::class, LinkDeactivated::class, LinkReactivated::class]);
    Link::saving(static fn (Link $link): ?bool => in_array($link->slug, ['veto-active', 'veto-inactive', 'veto-create'], true) ? false : null);

    expect(fn () => CreateLink::run(['name' => 'Cancelled', 'slug' => 'veto-create', 'destination_url' => 'https://merchant.example/cancelled']))
        ->toThrow(RuntimeException::class, 'creation was cancelled')
        ->and(fn () => UpdateLink::run($active, ['name' => 'Changed']))->toThrow(RuntimeException::class, 'update was cancelled')
        ->and(fn () => DeactivateLink::run($active))->toThrow(RuntimeException::class, 'deactivation was cancelled')
        ->and(fn () => ReactivateLink::run($inactive))->toThrow(RuntimeException::class, 'reactivation was cancelled');

    expect(Link::query()->where('slug', 'veto-create')->exists())->toBeFalse()
        ->and($active->fresh()->name)->toBe('Active')
        ->and($active->fresh()->deactivated_at)->toBeNull()
        ->and($inactive->fresh()->deactivated_at)->not->toBeNull();

    Event::assertNotDispatched(LinkCreated::class);
    Event::assertNotDispatched(LinkUpdated::class);
    Event::assertNotDispatched(LinkDeactivated::class);
    Event::assertNotDispatched(LinkReactivated::class);
});

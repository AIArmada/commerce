<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentGrowth\Resources\ExperimentResource;
use AIArmada\FilamentGrowth\Resources\VariantResource\Pages\CreateVariant;
use AIArmada\Growth\Models\Experiment;
use AIArmada\Growth\Models\Variant;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {
    filament()->setCurrentPanel('admin');

    Variant::query()->delete();
    Experiment::query()->delete();
    TrackedProperty::query()->delete();
});

function filamentGrowthRedirectUser(): User
{
    return User::query()->create([
        'name' => 'Growth Redirect User ' . Str::random(6),
        'email' => 'growth-redirect-' . Str::lower(Str::random(8)) . '@example.com',
        'password' => 'secret',
    ]);
}

function filamentGrowthRedirectBindOwner(User $owner): void
{
    app()->bind(OwnerResolverInterface::class, fn (): OwnerResolverInterface => new class($owner) implements OwnerResolverInterface
    {
        public function __construct(private readonly User $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });
}

function filamentGrowthRedirectTrackedProperty(User $owner, string $name = 'Redirect Property'): TrackedProperty
{
    return OwnerContext::withOwner($owner, function () use ($name): TrackedProperty {
        return TrackedProperty::query()->create([
            'name' => $name . ' ' . Str::random(6),
            'slug' => Str::slug($name) . '-' . Str::lower(Str::random(6)),
            'write_key' => Str::random(40),
            'type' => 'website',
            'timezone' => 'UTC',
            'currency' => 'USD',
            'is_active' => true,
        ]);
    });
}

it('redirects variant creation to experiment creation when no experiments exist', function (): void {
    $owner = filamentGrowthRedirectUser();
    $actor = filamentGrowthRedirectUser();
    filamentGrowthRedirectBindOwner($owner);
    filamentGrowthRedirectTrackedProperty($owner);
    $this->actingAs($actor);

    Livewire::test(CreateVariant::class)
        ->assertRedirect(ExperimentResource::getUrl('create'));

    $mailbox = app(NotificationMailbox::class);
    $mailbox->flush();
    expect($mailbox->pull())->toHaveCount(1);
});

it('redirects non-writable experiment variant creation to the experiments list', function (): void {
    config()->set('growth.owner.include_global', true);

    $owner = filamentGrowthRedirectUser();
    $actor = filamentGrowthRedirectUser();
    filamentGrowthRedirectTrackedProperty($owner);

    OwnerContext::withOwner(null, function (): void {
        $property = TrackedProperty::query()->create([
            'name' => 'Global Redirect Property ' . Str::random(6),
            'slug' => 'global-redirect-' . Str::lower(Str::random(6)),
            'write_key' => Str::random(40),
            'type' => 'website',
            'timezone' => 'UTC',
            'currency' => 'USD',
            'is_active' => true,
            'owner_type' => null,
            'owner_id' => null,
        ]);

        Experiment::factory()->global()->create([
            'tracked_property_id' => $property->getKey(),
            'name' => 'Global Redirect Experiment',
            'slug' => 'global-redirect-' . Str::lower(Str::random(6)),
            'status' => 'active',
        ]);
    });

    filamentGrowthRedirectBindOwner($owner);
    $this->actingAs($actor);

    Livewire::test(CreateVariant::class)
        ->assertRedirect(ExperimentResource::getUrl('index'));

    $mailbox = app(NotificationMailbox::class);
    $mailbox->flush();
    expect($mailbox->pull())->toHaveCount(1);
});

it('allows variant creation when a writable experiment exists', function (): void {
    $owner = filamentGrowthRedirectUser();
    $actor = filamentGrowthRedirectUser();
    $property = filamentGrowthRedirectTrackedProperty($owner);

    OwnerContext::withOwner($owner, function () use ($property): void {
        Experiment::factory()->create([
            'tracked_property_id' => $property->getKey(),
            'name' => 'Writable Redirect Experiment',
            'slug' => 'writable-redirect-' . Str::lower(Str::random(6)),
            'status' => 'active',
        ]);
    });

    filamentGrowthRedirectBindOwner($owner);
    $this->actingAs($actor);

    $page = Livewire::test(CreateVariant::class)
        ->assertOk()
        ->assertNoRedirect();

    OwnerContext::withOwner($owner, fn () => Experiment::query()->delete());

    $page->call('create')->assertForbidden();
});

it('denies variant creation when the experiments page is inaccessible', function (): void {
    filamentGrowthRedirectBindOwner(filamentGrowthRedirectUser());
    $this->actingAs(filamentGrowthRedirectUser());

    Livewire::test(CreateVariant::class)->assertForbidden();
});

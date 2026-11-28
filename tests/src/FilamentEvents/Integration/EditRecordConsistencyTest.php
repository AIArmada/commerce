<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Catalog\Models\EventTemplate;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\Events\Features\Venues\Models\VenueSpace;
use AIArmada\FilamentEvents\Contracts\TermFormExtension;
use AIArmada\FilamentEvents\Resources\EventOccurrenceResource;
use AIArmada\FilamentEvents\Resources\EventOccurrenceResource\Pages\EditEventOccurrence;
use AIArmada\FilamentEvents\Resources\EventResource;
use AIArmada\FilamentEvents\Resources\EventResource\Pages\EditEvent;
use AIArmada\FilamentEvents\Resources\EventSessionResource;
use AIArmada\FilamentEvents\Resources\EventSessionResource\Pages\EditEventSession;
use AIArmada\FilamentEvents\Resources\EventTaxonomyResource;
use AIArmada\FilamentEvents\Resources\EventTaxonomyResource\Pages\EditEventTaxonomy;
use AIArmada\FilamentEvents\Resources\EventTemplateResource;
use AIArmada\FilamentEvents\Resources\EventTemplateResource\Pages\EditEventTemplate;
use AIArmada\FilamentEvents\Resources\EventTermResource;
use AIArmada\FilamentEvents\Resources\EventTermResource\Pages\EditEventTerm;
use AIArmada\FilamentEvents\Resources\VenueSpaceResource;
use AIArmada\FilamentEvents\Resources\VenueSpaceResource\Pages\EditVenueSpace;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Events\RecordSaved;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

final class TermMetadataExtension implements TermFormExtension
{
    public function components(): array
    {
        return [TextInput::make('metadata.accreditation')];
    }
}

beforeEach(function (): void {
    config()->set('events.features.owner.enabled', false);
    Gate::before(static fn (): bool => true);
    $this->actingAs(User::factory()->create());

    $panel = Filament::getPanel('admin');
    Filament::setCurrentPanel($panel);

    foreach ([
        EventResource::class,
        EventOccurrenceResource::class,
        EventSessionResource::class,
        EventTemplateResource::class,
        EventTaxonomyResource::class,
        EventTermResource::class,
        VenueSpaceResource::class,
    ] as $resource) {
        Route::name('filament.admin.')->prefix('admin')->group(
            static fn () => $resource::registerRoutes($panel),
        );
    }
});

it('updates the held record through every domain-delegating edit save entry point', function (): void {
    $event = Event::factory()->create(['title' => 'Original Event']);
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => $event->id,
        'title' => 'Original Occurrence',
        'delivery_mode' => 'physical',
    ]);
    $session = EventSession::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'title' => 'Original Session',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
        'timezone' => 'UTC',
        'delivery_mode' => 'physical',
    ]);
    $template = EventTemplate::factory()->create(['name' => 'Original Template']);
    $taxonomy = EventTaxonomy::factory()->create(['name' => 'Original Taxonomy']);
    $term = EventTerm::factory()->create(['event_taxonomy_id' => $taxonomy->id, 'name' => 'Original Term']);
    $space = VenueSpace::factory()->create(['name' => 'Original Space']);

    $saved = [];

    EventFacade::listen(RecordSaved::class, static function (Model $record) use (&$saved): void {
        $saved[] = $record;
    });

    $pages = [
        [EditEvent::class, $event, 'title', 'Updated Event'],
        [EditEventOccurrence::class, $occurrence, 'title', 'Updated Occurrence'],
        [EditEventSession::class, $session, 'title', 'Updated Session'],
        [EditEventTemplate::class, $template, 'name', 'Updated Template'],
        [EditEventTaxonomy::class, $taxonomy, 'name', 'Updated Taxonomy'],
        [EditEventTerm::class, $term, 'name', 'Updated Term'],
        [EditVenueSpace::class, $space, 'name', 'Updated Space'],
    ];

    foreach ($pages as [$pageClass, $record, $field, $value]) {
        $saved = [];

        $page = Livewire::test($pageClass, ['record' => $record->getKey()]);
        $page->set('data.' . $field, $value);
        $page->call('save', false, false);

        $held = $page->instance()->getRecord();

        expect($held->getKey())->toBe($record->getKey())
            ->and($held->getAttribute($field))->toBe($value)
            ->and($saved)->toHaveCount(1)
            ->and($saved[0])->toBe($held)
            ->and($saved[0]->getAttribute($field))->toBe($value);
    }
});

it('persists and merges dotted EventTerm metadata extension fields through the edit save entry point', function (): void {
    config()->set('filament-events.resources.term_form_extensions', [TermMetadataExtension::class]);

    $taxonomy = EventTaxonomy::factory()->create();
    $term = EventTerm::factory()->create([
        'event_taxonomy_id' => $taxonomy->id,
        'name' => 'Metadata Extension Term',
        'metadata' => ['existing' => 'kept'],
    ]);

    $page = Livewire::test(EditEventTerm::class, ['record' => $term->getKey()]);
    $page->set('data.metadata.accreditation', 'accredited');
    $page->call('save', false, false);

    $held = $page->instance()->getRecord();

    expect($held->getAttribute('metadata'))->toBe([
        'existing' => 'kept',
        'accreditation' => 'accredited',
    ])->and(EventTerm::query()->findOrFail($term->id)->metadata)->toBe([
        'existing' => 'kept',
        'accreditation' => 'accredited',
    ]);
});

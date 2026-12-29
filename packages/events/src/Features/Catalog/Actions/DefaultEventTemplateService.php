<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Events\Contracts\EventTemplateService;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\ScheduleKind;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Catalog\Models\EventTemplate;
use AIArmada\Events\Features\Catalog\Models\EventTemplateItem;
use AIArmada\Events\Platform\EventContentNormalizer;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class DefaultEventTemplateService implements EventTemplateService
{
    private const array EVENT_OVERRIDES = [
        'title', 'slug', 'summary', 'description', 'type', 'schedule_kind', 'visibility',
        'delivery_mode', 'timezone', 'pricing_mode', 'registration_mode',
        'issue_passes_for_free', 'metadata',
    ];

    private const array OCCURRENCE_OVERRIDES = [
        'title', 'slug', 'starts_at', 'ends_at', 'timezone', 'visibility',
        'delivery_mode', 'capacity', 'pricing_mode', 'registration_mode',
        'issue_passes_for_free', 'metadata',
    ];

    private const array SESSION_OVERRIDES = [
        'title', 'slug', 'summary', 'description', 'starts_at', 'ends_at',
        'timezone', 'visibility', 'delivery_mode', 'capacity', 'sort_order',
        'pricing_mode', 'registration_mode', 'issue_passes_for_free', 'metadata',
    ];

    private const array GUARDED_OVERRIDES = [
        'id', 'owner_type', 'owner_id', 'created_by_type', 'created_by_id',
        'status', 'published_at', 'archived_at', 'cancelled_at',
        'event_template_id', 'templateable_type', 'templateable_id',
    ];

    public function __construct(
        private readonly EventContentNormalizer $contentNormalizer,
        private readonly CreateEventOccurrenceAction $createOccurrence,
        private readonly CreateEventSessionAction $createSession,
    ) {}

    public function publishedEventOptions(string $search): array
    {
        return OwnerScopeOverride::withoutIncludeGlobal(fn (): array => $this->searchPublishedEventTemplates($search));
    }

    /** @return array<string, string> */
    private function searchPublishedEventTemplates(string $search): array
    {
        $query = $this->publishedEventQuery();
        $pattern = LikeSearch::contains($search);
        $query->where(static function (Builder $nested) use ($pattern): void {
            LikeSearch::whereLike($nested, 'name', $pattern);
            LikeSearch::orWhereLike($nested, 'code', $pattern);
        });

        return $query->orderBy('name')->orderBy('id')->limit(50)
            ->get(['id', 'name', 'code'])
            ->mapWithKeys(fn (EventTemplate $template): array => [$template->id => $this->templateLabel($template)])
            ->all();
    }

    public function publishedEventLabel(string $templateId): ?string
    {
        if (! Str::isUuid($templateId)) {
            return null;
        }

        $template = OwnerScopeOverride::withoutIncludeGlobal(fn () => $this->publishedEventQuery()->whereKey($templateId)->first(['id', 'name', 'code']));

        return $template instanceof EventTemplate ? $this->templateLabel($template) : null;
    }

    public function createFromPublishedEventTemplate(string $templateId, mixed $actor): string
    {
        if (! $actor instanceof Authenticatable) {
            throw new AuthorizationException('An authenticated actor is required.');
        }

        Gate::forUser($actor)->authorize('create', ModelResolver::eventClass());

        return OwnerScopeOverride::withoutIncludeGlobal(fn (): string => DB::transaction(function () use ($templateId, $actor): string {
            $template = Str::isUuid($templateId)
                ? $this->publishedEventQuery()->whereKey($templateId)->lockForUpdate()->first()
                : null;

            if (! $template instanceof EventTemplate) {
                throw ValidationException::withMessages([
                    'event_template_id' => 'The selected published event template is not available.',
                ]);
            }

            Gate::forUser($actor)->authorize('view', $template);

            return (string) $this->createEventFromTemplate($template, [])->getKey();
        }));
    }

    /** @return Builder<EventTemplate> */
    private function publishedEventQuery(): Builder
    {
        return EventTemplate::query()
            ->where('template_type', 'event')
            ->where('status', 'published');
    }

    private function templateLabel(EventTemplate $template): string
    {
        return filled($template->code) ? "{$template->name} ({$template->code})" : $template->name;
    }

    public function createFromTemplate(string $templateId, array $overrides = []): string
    {
        $template = $this->findTemplate($templateId);

        $created = match ($template->template_type) {
            'event' => $this->createEventFromTemplate($template, $overrides),
            'occurrence' => $this->createOccurrenceFromTemplate($template, $overrides),
            'session' => $this->createSessionFromTemplate($template, $overrides),
            default => throw new InvalidArgumentException("Unknown template type: {$template->template_type}"),
        };

        return (string) $created->getKey();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createEventFromTemplate(EventTemplate $template, array $overrides): Event
    {
        $payload = $this->payload($template, $overrides, self::EVENT_OVERRIDES);

        return DB::transaction(function () use ($template, $payload): Event {
            $class = ModelResolver::eventClass();
            $event = new $class;

            if (! $event instanceof Event) {
                throw new InvalidArgumentException('The configured events model must extend the Catalog Event model.');
            }

            $scheduleKind = $payload['schedule_kind'] ?? ScheduleKind::Single->value;
            $scheduleKind = $scheduleKind instanceof ScheduleKind ? $scheduleKind->value : $scheduleKind;

            if (! is_string($scheduleKind) || ScheduleKind::tryFrom($scheduleKind) === null) {
                throw new InvalidArgumentException('Unknown schedule kind.');
            }

            $event->forceFill([
                ...$this->eventOwnerAttributes($template),
                'title' => $this->contentNormalizer->normalizeTitle((string) ($payload['title'] ?? $template->name)),
                'slug' => $payload['slug'] ?? Str::slug($template->name) . '-' . Str::random(6),
                'summary' => $this->contentNormalizer->normalizeSummary($payload['summary'] ?? $template->description),
                'description' => $this->contentNormalizer->normalizeDescription($payload['description'] ?? null),
                'type' => $payload['type'] ?? 'event',
                'schedule_kind' => $scheduleKind,
                'status' => 'draft',
                'visibility' => $payload['visibility'] ?? 'public',
                'delivery_mode' => $payload['delivery_mode'] ?? EventFormat::InPerson->value,
                'timezone' => $payload['timezone'] ?? config('events.defaults.timezone', 'UTC'),
                'pricing_mode' => $payload['pricing_mode'] ?? null,
                'registration_mode' => $payload['registration_mode'] ?? null,
                'issue_passes_for_free' => $payload['issue_passes_for_free'] ?? null,
                'metadata' => $payload['metadata'] ?? null,
            ])->save();

            $occurrences = [];
            $items = $template->items()->where('status', 'active')->orderBy('sort_order')->orderBy('id')->get();

            foreach ($items as $item) {
                if ($item->item_type !== 'occurrence') {
                    continue;
                }

                if (blank($item->item_key) || isset($occurrences[$item->item_key])) {
                    throw new InvalidArgumentException('Occurrence template item keys must be unique and non-empty.');
                }

                $occurrences[$item->item_key] = $this->materializeOccurrence($item, $event);
            }

            foreach ($items as $item) {
                if ($item->item_type !== 'session') {
                    continue;
                }

                $parentKey = $item->metadata['parent_occurrence_item_key'] ?? null;

                if (! is_string($parentKey) || ! isset($occurrences[$parentKey])) {
                    throw new InvalidArgumentException('A session template item must reference its parent occurrence item.');
                }

                $this->materializeItem($item, $event, $occurrences[$parentKey]);
            }

            return $event;
        });
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createOccurrenceFromTemplate(EventTemplate $template, array $overrides): EventOccurrence
    {
        $eventId = $overrides['event_id'] ?? $template->default_scope['event_id'] ?? null;

        if (! is_string($eventId) || $eventId === '') {
            throw new InvalidArgumentException('Cannot create occurrence from template without event_id in overrides or default_scope.');
        }

        $event = EventWriteGuard::findOrFail($eventId);

        if (! $event instanceof Event) {
            throw new InvalidArgumentException('The configured events model must extend the Catalog Event model.');
        }

        $payload = $this->payload($template, $overrides, self::OCCURRENCE_OVERRIDES);

        return DB::transaction(function () use ($template, $payload, $event): EventOccurrence {
            $occurrence = $this->createOccurrence->handle($event, [
                'title' => $payload['title'] ?? $template->name,
                'slug' => $payload['slug'] ?? null,
                'starts_at' => $payload['starts_at'] ?? CarbonImmutable::now()->addDay(),
                'ends_at' => $payload['ends_at'] ?? null,
                'timezone' => $payload['timezone'] ?? null,
                'visibility' => $payload['visibility'] ?? null,
                'delivery_mode' => $payload['delivery_mode'] ?? null,
                'capacity' => $payload['capacity'] ?? null,
                'pricing_mode' => $payload['pricing_mode'] ?? null,
                'registration_mode' => $payload['registration_mode'] ?? null,
                'issue_passes_for_free' => $payload['issue_passes_for_free'] ?? null,
                'metadata' => $payload['metadata'] ?? null,
            ]);

            foreach ($template->items()->where('status', 'active')->orderBy('sort_order')->orderBy('id')->get() as $item) {
                $this->materializeItem($item, $event, $occurrence);
            }

            return $occurrence;
        });
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createSessionFromTemplate(EventTemplate $template, array $overrides): EventSession
    {
        $occurrenceId = $overrides['event_occurrence_id'] ?? $template->default_scope['event_occurrence_id'] ?? null;

        if (! is_string($occurrenceId) || $occurrenceId === '') {
            throw new InvalidArgumentException('Cannot create session from template without event_occurrence_id in overrides or default_scope.');
        }

        $occurrenceClass = ModelResolver::occurrenceClass();

        /** @var EventOccurrence $occurrence */
        $occurrence = $occurrenceClass::query()->whereKey($occurrenceId)->firstOrFail();
        EventWriteGuard::findOrFail($occurrence->event_id);

        $payload = $this->payload($template, $overrides, self::SESSION_OVERRIDES);

        return DB::transaction(fn (): EventSession => $this->createSession->handle($occurrence, [
            'title' => $payload['title'] ?? $template->name,
            'slug' => $payload['slug'] ?? null,
            'summary' => $payload['summary'] ?? $template->description,
            'description' => $payload['description'] ?? null,
            'starts_at' => $payload['starts_at'] ?? CarbonImmutable::now(),
            'ends_at' => $payload['ends_at'] ?? null,
            'timezone' => $payload['timezone'] ?? null,
            'visibility' => $payload['visibility'] ?? null,
            'delivery_mode' => $payload['delivery_mode'] ?? null,
            'capacity' => $payload['capacity'] ?? null,
            'sort_order' => $payload['sort_order'] ?? null,
            'pricing_mode' => $payload['pricing_mode'] ?? null,
            'registration_mode' => $payload['registration_mode'] ?? null,
            'issue_passes_for_free' => $payload['issue_passes_for_free'] ?? null,
            'metadata' => $payload['metadata'] ?? null,
        ]));
    }

    private function materializeOccurrence(EventTemplateItem $item, Event $event): EventOccurrence
    {
        $payload = $item->payload ?? [];

        return $this->createOccurrence->handle($event, [
            'title' => $payload['title'] ?? "Occurrence {$item->item_key}",
            'slug' => $payload['slug'] ?? null,
            'starts_at' => $payload['starts_at'] ?? CarbonImmutable::now()->addDay(),
            'ends_at' => $payload['ends_at'] ?? null,
            'timezone' => $payload['timezone'] ?? null,
            'visibility' => $payload['visibility'] ?? null,
            'delivery_mode' => $payload['delivery_mode'] ?? null,
            'capacity' => $payload['capacity'] ?? null,
            'pricing_mode' => $payload['pricing_mode'] ?? null,
            'registration_mode' => $payload['registration_mode'] ?? null,
            'issue_passes_for_free' => $payload['issue_passes_for_free'] ?? null,
            'metadata' => $payload['metadata'] ?? null,
        ]);
    }

    private function materializeItem(
        EventTemplateItem $item,
        Event $event,
        ?EventOccurrence $occurrence = null,
    ): void {
        switch ($item->item_type) {
            case 'session':
                $payload = $item->payload ?? [];
                if (! $occurrence instanceof EventOccurrence) {
                    throw new InvalidArgumentException('A session template item requires an occurrence.');
                }

                $this->createSession->handle($occurrence, [
                    'title' => $payload['title'] ?? "Session {$item->item_key}",
                    'slug' => $payload['slug'] ?? null,
                    'summary' => $payload['summary'] ?? null,
                    'description' => $payload['description'] ?? null,
                    'starts_at' => $payload['starts_at'] ?? CarbonImmutable::now(),
                    'ends_at' => $payload['ends_at'] ?? null,
                    'timezone' => $payload['timezone'] ?? null,
                    'visibility' => $payload['visibility'] ?? null,
                    'delivery_mode' => $payload['delivery_mode'] ?? null,
                    'capacity' => $payload['capacity'] ?? null,
                    'sort_order' => $payload['sort_order'] ?? null,
                    'pricing_mode' => $payload['pricing_mode'] ?? null,
                    'registration_mode' => $payload['registration_mode'] ?? null,
                    'issue_passes_for_free' => $payload['issue_passes_for_free'] ?? null,
                    'metadata' => $payload['metadata'] ?? null,
                ]);

                break;

            default:
                break;
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  list<string>  $allowed
     * @return array<string, mixed>
     */
    private function payload(EventTemplate $template, array $overrides, array $allowed): array
    {
        $this->assertOverridesSafe($overrides);

        $payload = $template->getAttribute('payload');

        return array_merge(
            is_array($payload) ? $payload : [],
            Arr::only($overrides, $allowed),
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function assertOverridesSafe(array $overrides): void
    {
        $templateConfig = OwnerScopeConfigFactory::forModelClass(EventTemplate::class);
        $eventConfig = OwnerScopeConfigFactory::forModelClass(ModelResolver::eventClass());
        $guarded = [
            ...self::GUARDED_OVERRIDES,
            $templateConfig->ownerTypeColumn,
            $templateConfig->ownerIdColumn,
            $eventConfig->ownerTypeColumn,
            $eventConfig->ownerIdColumn,
        ];

        foreach (array_values(array_unique($guarded)) as $key) {
            if (array_key_exists($key, $overrides)) {
                throw new InvalidArgumentException(sprintf('Template overrides cannot set [%s].', $key));
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function eventOwnerAttributes(EventTemplate $template): array
    {
        $templateConfig = OwnerScopeConfigFactory::forModelClass(EventTemplate::class);
        $eventConfig = OwnerScopeConfigFactory::forModelClass(ModelResolver::eventClass());

        return [
            $eventConfig->ownerTypeColumn => $template->getAttribute($templateConfig->ownerTypeColumn),
            $eventConfig->ownerIdColumn => $template->getAttribute($templateConfig->ownerIdColumn),
        ];
    }

    private function findTemplate(string $templateId): EventTemplate
    {
        if (! Str::isUuid($templateId)) {
            throw ValidationException::withMessages(['event_template_id' => 'A valid event template ID is required.']);
        }

        return EventTemplate::query()->whereKey($templateId)->firstOrFail();
    }
}

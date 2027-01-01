<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Pages;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Platform\ModelResolver;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Infolists;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Override;
use UnitEnum;

final class EventPublicPreview extends Page
{
    use VerifiesRecordOwnerContext {
        hydrateVerifiesRecordOwnerContext as private hydrateOwnerGuard;
    }

    private const array PUBLIC_OCCURRENCE_STATUSES = [
        'scheduled',
        'published',
        'live',
        'delayed',
        'postponed',
        'rescheduled',
        'cancelled',
        'completed',
    ];

    private const array PUBLIC_SCHEDULE_VISIBILITIES = ['public', 'unlisted'];

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-eye';

    protected static ?string $title = 'Public Preview';

    protected static ?string $slug = 'events/public-preview/{eventId}';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public ?string $eventId = null;

    #[Locked]
    public ?Event $event = null;

    public function mount(?string $eventId = null): void
    {
        // Uniform 404: missing, malformed, and cross-owner ids are
        // indistinguishable, so the URL never leaks event existence across
        // owners. The UUID check also keeps malformed ids from reaching a
        // uuid-typed column comparison (a 500 on PostgreSQL) — events use
        // HasUuids keys.
        if ($eventId === null || $eventId === '' || ! Str::isUuid($eventId)) {
            abort(404);
        }

        $event = OwnerUiScope::apply(ModelResolver::eventClass()::query(), includeGlobal: false)->find($eventId);

        if (! $event instanceof Event || ! Gate::forUser(Filament::auth()->user())->allows('view', $event)) {
            abort(404);
        }

        $this->eventId = $eventId;
        $this->event = $event;
        $this->loadPreviewRelations();
    }

    public function hydrateVerifiesRecordOwnerContext(): void
    {
        $this->hydrateOwnerGuard();

        if ($this->event === null) {
            return;
        }

        if (! Gate::forUser(Filament::auth()->user())->allows('view', $this->event)) {
            $this->failOwnerGuard();

            return;
        }

        $this->loadPreviewRelations();
    }

    private function loadPreviewRelations(): void
    {
        if (! $this->event instanceof Event) {
            return;
        }

        $now = now();
        $publicTicketScope = static function (Relation $relation): void {
            $relation->getQuery()
                ->where('status', 'active')
                ->where('visibility', 'public')
                ->orderBy('sort_order')
                ->orderBy('name');
        };
        $publicScheduleScope = static function (Relation $relation): void {
            $query = $relation->getQuery();
            $table = $query->getModel()->getTable();

            $query
                ->whereIn("{$table}.status", self::PUBLIC_OCCURRENCE_STATUSES)
                ->whereIn("{$table}.visibility", self::PUBLIC_SCHEDULE_VISIBILITIES)
                ->whereNotNull("{$table}.starts_at")
                ->orderBy("{$table}.starts_at")
                ->orderBy("{$table}.created_at")
                ->orderBy("{$table}.id");
        };

        $this->event->load([
            'occurrences' => $publicScheduleScope,
            'occurrences.ticketTypes' => $publicTicketScope,
            'occurrences.sessions' => $publicScheduleScope,
            'occurrences.sessions.ticketTypes' => $publicTicketScope,
            'involvements',
            'ticketTypes' => $publicTicketScope,
            'updates' => static function (Relation $relation) use ($now): void {
                $query = $relation->getQuery();
                $table = $query->getModel()->getTable();

                $query
                    ->where("{$table}.is_pinned", true)
                    ->where("{$table}.visibility", 'public')
                    ->whereNotNull("{$table}.published_at")
                    ->where("{$table}.published_at", '<=', $now)
                    ->whereNull("{$table}.archived_at")
                    ->where(static function (Builder $window) use ($table, $now): void {
                        $window
                            ->whereNull("{$table}.starts_showing_at")
                            ->orWhere("{$table}.starts_showing_at", '<=', $now);
                    })
                    ->where(static function (Builder $window) use ($table, $now): void {
                        $window
                            ->whereNull("{$table}.stops_showing_at")
                            ->orWhere("{$table}.stops_showing_at", '>', $now);
                    })
                    ->orderByDesc("{$table}.published_at")
                    ->orderByDesc("{$table}.created_at");
            },
        ]);
    }

    /**
     * @return list<array{name: string, scope: string, price: string, status: string}>
     */
    public function ticketEntries(): array
    {
        if (! $this->event instanceof Event) {
            return [];
        }

        $entries = [];
        $append = static function (iterable $tickets, string $scope) use (&$entries): void {
            foreach ($tickets as $ticket) {
                if (! $ticket instanceof Model) {
                    continue;
                }

                $ticketId = (string) $ticket->getKey();

                if (isset($entries[$ticketId])) {
                    continue;
                }

                $price = $ticket->getAttribute('price');
                $currency = $ticket->getAttribute('currency');
                $status = $ticket->getAttribute('status');
                $status = $status instanceof BackedEnum ? $status->value : (string) $status;

                $entries[$ticketId] = [
                    'name' => (string) $ticket->getAttribute('name'),
                    'scope' => $scope,
                    'price' => is_int($price)
                        ? MoneyFormatter::formatMinor($price, is_string($currency) ? $currency : null)
                        : (string) ($price ?? ''),
                    'status' => $status,
                ];
            }
        };

        $append($this->event->relationLoaded('ticketTypes') ? $this->event->ticketTypes : [], 'Event');

        if ($this->event->relationLoaded('occurrences')) {
            foreach ($this->event->occurrences as $occurrence) {
                if (! $occurrence instanceof EventOccurrence) {
                    continue;
                }

                $occurrenceScope = (string) ($occurrence->getAttribute('title') ?? '');
                $append($occurrence->relationLoaded('ticketTypes') ? $occurrence->ticketTypes : [], $occurrenceScope);

                if (! $occurrence->relationLoaded('sessions')) {
                    continue;
                }

                foreach ($occurrence->sessions as $session) {
                    if (! $session instanceof Model) {
                        continue;
                    }

                    $sessionScope = (string) ($session->getAttribute('title') ?? $occurrenceScope);
                    $append($session->relationLoaded('ticketTypes') ? $session->ticketTypes : [], $sessionScope);
                }
            }
        }

        return array_values($entries);
    }

    protected function ownerGuardedPropName(): string
    {
        return 'event';
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-events.navigation.group');
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema
            ->record($this->event)
            ->schema([
                Section::make('Event Details')
                    ->schema([
                        Infolists\Components\TextEntry::make('title')->size('lg'),
                        Infolists\Components\TextEntry::make('summary'),
                        Infolists\Components\TextEntry::make('description'),
                        Infolists\Components\TextEntry::make('status')->badge(),
                        Infolists\Components\TextEntry::make('delivery_mode')
                            ->badge()
                            ->formatStateUsing(static function (mixed $state): string {
                                $value = (string) ($state instanceof BackedEnum ? $state->value : $state);

                                return EventFormat::tryFrom($value)?->label() ?? $value;
                            }),
                    ]),
                Section::make('Occurrences')
                    ->schema([
                        Infolists\Components\RepeatableEntry::make('occurrences')
                            ->schema([
                                Infolists\Components\TextEntry::make('title'),
                                Infolists\Components\TextEntry::make('starts_at')->dateTime(),
                                Infolists\Components\TextEntry::make('ends_at')->dateTime(),
                                Infolists\Components\TextEntry::make('status')->badge(),
                            ])->columns(4),
                    ])->collapsible(),
                Section::make('Speakers & Organizers')
                    ->schema([
                        Infolists\Components\RepeatableEntry::make('involvements')
                            ->schema([
                                Infolists\Components\TextEntry::make('role_code')->badge(),
                                Infolists\Components\TextEntry::make('prominence')->badge(),
                            ])->columns(2),
                    ])->collapsible(),
                Section::make('Updates & Notices')
                    ->schema([
                        Infolists\Components\RepeatableEntry::make('updates')
                            ->schema([
                                Infolists\Components\TextEntry::make('title'),
                                Infolists\Components\TextEntry::make('message'),
                                Infolists\Components\TextEntry::make('severity')->badge(),
                            ]),
                    ])->collapsible(),
                Section::make('Ticket Types')
                    ->schema([
                        Infolists\Components\RepeatableEntry::make('ticketEntries')
                            ->state(fn (): array => $this->ticketEntries())
                            ->schema([
                                Infolists\Components\TextEntry::make('name'),
                                Infolists\Components\TextEntry::make('scope'),
                                Infolists\Components\TextEntry::make('price'),
                                Infolists\Components\TextEntry::make('status')->badge(),
                            ])->columns(4),
                    ])->collapsible(),
            ]);
    }

    public function hasLogo(): bool
    {
        return false;
    }

    public function getView(): string
    {
        return 'filament-panels::pages.simple';
    }
}

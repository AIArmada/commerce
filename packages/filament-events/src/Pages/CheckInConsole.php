<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Pages;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\Events\Contracts\EventAdministrativeCheckIn;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use UnitEnum;

final class CheckInConsole extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?string $title = 'Check-In Console';

    protected static ?string $slug = 'events/check-in';

    public ?string $passOrRegistration = '';

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->getFilteredQuery())
            ->columns([
                TextColumn::make('pass_no')->label('Pass #')->searchable()->copyable(),
                TextColumn::make('registration.registration_no')->label('Registration #')->copyable(),
                TextColumn::make('registration.registrant_type')->badge(),
                TextColumn::make('status')->badge(),
                TextColumn::make('issued_at')->dateTime()->sortable(),
            ])
            ->filters([])
            ->actions([
                Action::make('checkIn')
                    ->label('Check In')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->authorize(fn (Model $record): bool => $this->canCheckInPass($record))
                    ->action(function (Model $record): void {
                        try {
                            app(EventAdministrativeCheckIn::class)->checkInPass((string) $record->getKey(), Filament::auth()->user());
                        } catch (ValidationException | InvalidArgumentException | ModelNotFoundException) {
                            $this->notifyCheckInFailed();
                        }
                    })
                    ->visible(fn (Model $record): bool => method_exists($record, 'isValid') && $record->isValid()),
            ]);
    }

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user !== null
            && parent::canAccess()
            && Gate::forUser($user)->allows('viewAny', ModelResolver::registrationClass());
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-events.navigation.group');
    }

    private function getFilteredQuery(): Builder
    {
        $query = Pass::query()
            ->with(['registration.event.owner'])
            ->where('registration_type', (new (ModelResolver::registrationClass()))->getMorphClass())
            ->whereHasMorph(
                'registration',
                [ModelResolver::registrationClass()],
                fn (Builder $registrationQuery): Builder => $registrationQuery
                    ->whereHas('event', fn (Builder $eventQuery): Builder => OwnerUiScope::apply($eventQuery, includeGlobal: false))
            );

        $search = mb_trim($this->passOrRegistration ?? '');

        if ($search !== '') {
            $pattern = LikeSearch::contains($search);

            $query->where(function (Builder $q) use ($pattern): void {
                LikeSearch::whereLike($q, 'pass_no', $pattern);
                $q->orWhereHasMorph(
                    'registration',
                    [ModelResolver::registrationClass()],
                    fn (Builder $r) => LikeSearch::whereLike($r, 'registration_no', $pattern),
                );
            });
        }

        return $query->latest();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('search')
                ->label('Search')
                ->form([
                    TextInput::make('query')
                        ->maxLength(255)
                        ->label('Pass Number or Registration #')
                        ->placeholder('e.g. PASS-ABC123 or REG-001')
                        ->autocomplete(false),
                ])
                ->action(function (array $data): void {
                    $this->passOrRegistration = $data['query'] ?? '';
                    $this->resetPage();
                }),
            Action::make('walkIn')
                ->label('Walk-In Check-In')
                ->icon('heroicon-o-user-plus')
                ->color('warning')
                ->authorize(fn (): bool => static::canAccess())
                ->form([
                    Select::make('event_id')
                        ->label('Event')
                        ->searchable()
                        ->getSearchResultsUsing(function (string $search): array {
                            $query = $this->walkInEvents();
                            LikeSearch::whereLike($query, 'title', LikeSearch::contains($search));

                            return $query
                                ->orderBy('title')
                                ->limit(50)
                                ->get()
                                ->filter($this->canManageAdmissions(...))
                                ->pluck('title', 'id')
                                ->all();
                        })
                        ->getOptionLabelUsing(function (mixed $value): ?string {
                            if (! is_string($value) || ! Str::isUuid($value)) {
                                return null;
                            }

                            $event = $this->walkInEvents()->find($value);

                            return $event !== null && $this->canManageAdmissions($event) ? (string) $event->getAttribute('title') : null;
                        })
                        ->required(),
                    TextInput::make('attendee_name')->label('Name')->maxLength(255),
                    TextInput::make('attendee_email')->label('Email')->email()->maxLength(255),
                ])
                ->action(function (array $data): void {
                    try {
                        app(EventAdministrativeCheckIn::class)->checkInWalkIn(
                            $data['event_id'],
                            Filament::auth()->user(),
                            $data['attendee_name'] ?? null,
                            $data['attendee_email'] ?? null,
                        );
                    } catch (ValidationException | InvalidArgumentException | ModelNotFoundException) {
                        $this->notifyCheckInFailed();
                    }
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                EmbeddedTable::make(),
            ]);
    }

    private function canCheckInPass(Model $record): bool
    {
        $registration = $record->getRelationValue('registration');

        if (! $registration instanceof Model) {
            return false;
        }

        $event = $registration->relationLoaded('event') ? $registration->getRelation('event') : null;

        return $event instanceof Model && $this->canManageAdmissions($event);
    }

    /** @return Builder<Model> */
    private function walkInEvents(): Builder
    {
        /** @var class-string<Model> $eventClass */
        $eventClass = ModelResolver::eventClass();

        return OwnerUiScope::apply($eventClass::query(), includeGlobal: false)
            ->with('owner')
            ->whereHas('occurrences', fn (Builder $query): Builder => $query->whereIn(
                'status',
                config('events.lifecycle.occurrence.walk_in_accepting_statuses', ['scheduled', 'published', 'live']),
            ));
    }

    private function canManageAdmissions(Model $event): bool
    {
        $user = Filament::auth()->user();

        return $user !== null
            && app(CatalogApi::class)->actorCanManageAdmissions($user, (string) $event->getKey());
    }

    private function notifyCheckInFailed(): void
    {
        Notification::make()
            ->title('Check-in failed')
            ->body('This pass or registration is no longer eligible for check-in.')
            ->danger()
            ->send();
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Tables;

use AIArmada\Addressing\Contracts\ResolutionGapCuration;
use AIArmada\Addressing\Data\AddressLevelDefinition;
use AIArmada\Addressing\Support\CountryAddressProfileResolver;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\FilamentAddressing\Persistence\AddressingFilterOptions;
use AIArmada\FilamentAddressing\Resources\AddressAreaResource;
use AIArmada\FilamentAddressing\Resources\ResolutionGapResource;
use AIArmada\FilamentAddressing\Rules\AddressAreasBelongToCountry;
use Filament\Actions;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;

final class ResolutionGapTable
{
    public static function make(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['matchedArea']))
            ->columns([
                TextColumn::make('value')
                    ->searchable()
                    ->sortable()
                    ->url(fn (Model $record): string => ResolutionGapResource::getUrl('view', ['record' => $record])),
                TextColumn::make('country_code')
                    ->label('Country')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('role')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('reason')
                    ->badge()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->sortable(),
                TextColumn::make('hits')
                    ->sortable(),
                TextColumn::make('last_seen_at')
                    ->label('Last seen')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('matchedArea.name')
                    ->label('Matched area')
                    ->url(fn (Model $record): ?string => ($matched = $record->getRelationValue('matchedArea')) instanceof Model
                        ? AddressAreaResource::getUrl('view', ['record' => $matched])
                        : null)
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('country_code')
                    ->label('Country')
                    ->options(fn (): array => AddressingFilterOptions::countryOptions())
                    ->searchable(),
                SelectFilter::make('role')
                    ->options(fn (): array => AddressingFilterOptions::gapRoles())
                    ->searchable(),
                SelectFilter::make('reason')
                    ->options([
                        'unmatched' => 'Unmatched',
                        'ambiguous' => 'Ambiguous',
                    ]),
                SelectFilter::make('status')
                    ->options([
                        'open' => 'Open',
                        'matched' => 'Matched',
                        'ignored' => 'Ignored',
                    ]),
            ])
            ->recordActions([
                Actions\Action::make('match')
                    ->label('Match to area')
                    ->icon('heroicon-o-link')
                    ->visible(fn (Model $record): bool => self::matchActionVisible($record))
                    ->disabled(fn (Model $record): bool => self::matchDisabledReason($record) !== null)
                    ->tooltip(fn (Model $record): ?string => self::matchDisabledReason($record))
                    ->form(fn (Model $record): array => [
                        Placeholder::make('evidence')
                            ->label('Gap evidence')
                            ->content(self::evidenceSummary($record)),
                        Select::make('address_area_id')
                            ->label('Area')
                            ->required()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => self::searchAreas($search, $record))
                            ->getOptionLabelUsing(fn (mixed $value): ?string => self::areaOptionLabel($value))
                            ->noSearchResultsMessage('No matching area found. If the area is missing, create it in the Areas resource first, then match.')
                            ->rules([new AddressAreasBelongToCountry($record->getAttribute('country_code'))]),
                    ])
                    ->action(function (Model $record, array $data): void {
                        self::runMatch($record, $data);
                    }),
                Actions\Action::make('ignore')
                    ->label('Ignore')
                    ->icon('heroicon-o-eye-slash')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => self::ignoreActionVisible($record))
                    ->action(function (Model $record): void {
                        self::runIgnore($record);
                    }),
            ])
            ->toolbarActions([
                Actions\BulkAction::make('ignore_selected')
                    ->label('Ignore selected')
                    ->icon('heroicon-o-eye-slash')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->visible(fn (): bool => self::mutatingActionsEnabled())
                    ->action(function (Collection $records): void {
                        self::runBulkIgnore($records);
                    }),
            ])
            ->defaultSort('hits', 'desc')
            ->paginated([10, 25, 50, 100]);
    }

    public static function mutatingActionsEnabled(): bool
    {
        return ! ResolutionGapResource::isReadOnly()
            && (bool) config('filament-addressing.features.gap_actions', true);
    }

    public static function matchActionVisible(Model $record): bool
    {
        return self::mutatingActionsEnabled()
            && ! AddressAreaResource::isReadOnly()
            && OwnerUiScope::canMutateRecord($record)
            && ResolutionGapResource::canEdit($record)
            && $record->getAttribute('status') === 'open';
    }

    public static function matchDisabledReason(Model $record): ?string
    {
        if ($record->getAttribute('reason') !== 'unmatched') {
            return $record->getAttribute('reason') === 'ambiguous'
                ? 'Ambiguous gaps need data cleanup before they can be matched to an area.'
                : 'Only gaps with an unmatched reason can be matched to an area.';
        }

        if ($record->getAttribute('role') === 'state') {
            return 'States have no alias table. Fix the integration prefix rules or rename the provider state instead.';
        }

        return null;
    }

    public static function ignoreActionVisible(Model $record): bool
    {
        return self::mutatingActionsEnabled()
            && OwnerUiScope::canMutateRecord($record)
            && ResolutionGapResource::canEdit($record)
            && $record->getAttribute('status') !== 'ignored';
    }

    /** @return array<string, string> */
    public static function searchAreas(string $search, Model $record): array
    {
        $search = mb_trim($search);

        if ($search === '') {
            return [];
        }

        $definition = app(CountryAddressProfileResolver::class)->definitionForRole((string) $record->getAttribute('country_code'), (string) $record->getAttribute('role'));

        if ($definition === null || $definition['level']->kind !== 'area') {
            return [];
        }

        $areaClass = AddressAreaResource::getModel();
        $needle = LikeSearch::contains($search);

        return $areaClass::query()
            ->where('country_code', mb_strtoupper(mb_trim((string) $record->getAttribute('country_code'))))
            ->where('is_active', true)
            ->when(self::areaTypes($definition['level']) !== [], fn (Builder $query): Builder => $query->whereIn('type', self::areaTypes($definition['level'])))
            ->when(self::areaLevels($definition['level']) !== [], fn (Builder $query): Builder => $query->whereIn('level', self::areaLevels($definition['level'])))
            ->where(function (Builder $searchQuery) use ($needle): void {
                LikeSearch::whereLike($searchQuery, 'name', $needle);
                LikeSearch::orWhereLike($searchQuery, 'slug', $needle);
                LikeSearch::orWhereLike($searchQuery, 'code', $needle);
            })
            ->with('parent')
            ->orderBy('name')
            ->limit(50)
            ->get()
            ->filter(static fn (Model $area): bool => AddressAreaResource::canView($area))
            ->mapWithKeys(static fn (Model $area): array => [(string) $area->getKey() => self::areaLabel($area)])
            ->toArray();
    }

    /** @param array<string, mixed> $data */
    public static function runMatch(Model $record, array $data): void
    {
        self::assertGapCanMutate($record);

        $areaId = $data['address_area_id'] ?? null;

        if (! is_string($areaId) || mb_trim($areaId) === '') {
            throw new LogicException('An area must be selected to match a resolution gap.');
        }

        $areaClass = AddressAreaResource::getModel();
        $area = $areaClass::query()->whereKey(mb_trim($areaId))->firstOrFail();

        abort_unless(
            ! AddressAreaResource::isReadOnly()
                && AddressAreaResource::canView($area)
                && AddressAreaResource::canEdit($area),
            403,
        );

        app(ResolutionGapCuration::class)->match((string) $record->getKey(), (string) $area->getKey(), self::actor());

        Notification::make()
            ->title('Gap matched')
            ->success()
            ->send();
    }

    public static function runIgnore(Model $record): void
    {
        self::assertGapCanMutate($record);
        app(ResolutionGapCuration::class)->ignore((string) $record->getKey());

        Notification::make()
            ->title('Gap ignored')
            ->success()
            ->send();
    }

    public static function runBulkIgnore(Collection $records): void
    {
        if (! self::mutatingActionsEnabled()) {
            abort(403);
        }

        $gaps = [];

        foreach ($records as $record) {
            if ($record->getAttribute('status') === 'ignored') {
                continue;
            }

            self::assertGapCanMutate($record);
            $gaps[] = $record;
        }

        $ignored = 0;

        foreach ($gaps as $record) {
            app(ResolutionGapCuration::class)->ignore((string) $record->getKey());
            $ignored++;
        }

        Notification::make()
            ->title("{$ignored} gaps ignored")
            ->success()
            ->send();
    }

    private static function assertGapCanMutate(Model $record): void
    {
        abort_unless(self::mutatingActionsEnabled(), 403);

        $current = ResolutionGapResource::getEloquentQuery()->whereKey($record->getKey())->firstOrFail();
        abort_unless(
            OwnerUiScope::canMutateRecord($current) && ResolutionGapResource::canEdit($current),
            403,
        );
    }

    private static function areaOptionLabel(mixed $value): ?string
    {
        if (! is_string($value) || mb_trim($value) === '') {
            return null;
        }

        $areaClass = AddressAreaResource::getModel();
        $area = $areaClass::query()->with('parent')->whereKey(mb_trim($value))->first();

        if (! $area instanceof Model || ! AddressAreaResource::canView($area)) {
            return null;
        }

        return self::areaLabel($area);
    }

    private static function areaLabel(Model $area): string
    {
        $label = sprintf('%s — %s', (string) $area->getAttribute('name'), (string) $area->getAttribute('type'));

        if ($area->getAttribute('level') !== null) {
            $label .= sprintf(' · level %d', (int) $area->getAttribute('level'));
        }

        $parent = $area->getRelationValue('parent');

        if ($parent instanceof Model) {
            $label .= sprintf(' · under %s', (string) $parent->getAttribute('name'));
        }

        return $label;
    }

    private static function evidenceSummary(Model $record): string
    {
        $lines = [
            sprintf('Value: %s', (string) $record->getAttribute('value')),
            sprintf('Source: %s · Country: %s · Role: %s', (string) $record->getAttribute('source'), (string) $record->getAttribute('country_code'), (string) $record->getAttribute('role')),
            sprintf('Hits: %d · Reason: %s', (int) $record->getAttribute('hits'), (string) $record->getAttribute('reason')),
        ];

        if (is_array($record->getAttribute('context')) && $record->getAttribute('context') !== []) {
            $lines[] = 'Sample: ' . json_encode($record->getAttribute('context'));
        }

        return implode("\n", $lines);
    }

    /** @return list<string> */
    private static function areaTypes(AddressLevelDefinition $level): array
    {
        return $level->areaTypes !== []
            ? $level->areaTypes
            : ($level->areaType !== null ? [$level->areaType] : []);
    }

    /** @return list<int> */
    private static function areaLevels(AddressLevelDefinition $level): array
    {
        return $level->areaLevels !== []
            ? $level->areaLevels
            : ($level->areaLevel !== null ? [$level->areaLevel] : []);
    }

    private static function actor(): ?string
    {
        $user = auth()->user();

        if ($user === null) {
            return null;
        }

        $email = $user->getAttribute('email');

        return is_string($email) && mb_trim($email) !== '' ? $email : (string) $user->getKey();
    }
}

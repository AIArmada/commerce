<?php

declare(strict_types=1);

namespace AIArmada\FilamentCustomers\Resources\CustomerResource\Tables;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Customers\Enums\CustomerStatus;
use AIArmada\Customers\Features\Identity\Api\IdentityApi;
use AIArmada\Customers\Features\Segmentation\Api\SegmentationApi;
use AIArmada\Customers\Models\Customer;
use AIArmada\FilamentCustomers\Resources\CustomerResource;
use AIArmada\FilamentCustomers\Support\PrimaryEmailResolver;
use Carbon\CarbonImmutable;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\LazyCollection;
use Throwable;

final class CustomersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('full_name')
                    ->label('Customer')
                    ->searchable(['first_name', 'last_name'])
                    ->sortable(query: static function (Builder $query, string $direction): Builder {
                        abort_unless(in_array($direction, ['asc', 'desc'], true), 422);

                        return $query->orderBy('last_name', $direction)->orderBy('first_name', $direction);
                    })
                    ->description(fn (Customer $record): ?string => PrimaryEmailResolver::resolve($record)),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state->label())
                    ->color(fn ($state) => $state->color()),

                TextColumn::make('company')
                    ->label('Company')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),

                IconColumn::make('accepts_marketing')
                    ->label('Marketing')
                    ->boolean()
                    ->toggleable(),

                TextColumn::make('segments.name')
                    ->label('Segments')
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Joined')
                    ->dateTime('d M Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options(
                        collect(CustomerStatus::cases())
                            ->mapWithKeys(fn ($status) => [$status->value => $status->label()])
                    ),

                TernaryFilter::make('accepts_marketing')
                    ->label('Accepts Marketing'),

                SelectFilter::make('segments')
                    ->options(static fn (SelectFilter $filter): array => self::segmentOptionsForValues(
                        (array) ($filter->getState()['values'] ?? []),
                    ))
                    ->getSearchResultsUsing(static function (string $search): array {
                        $query = self::segmentOptionsQuery();
                        LikeSearch::whereLike($query, 'name', LikeSearch::contains($search));

                        return $query->orderBy('name')->orderBy('id')->limit(50)->pluck('name', 'id')->all();
                    })
                    ->getOptionLabelsUsing(static fn (array $values): array => self::segmentOptionsForValues($values))
                    ->query(static function (Builder $query, array $data): Builder {
                        $values = array_values(array_filter($data['values'] ?? []));

                        if ($values === []) {
                            return $query;
                        }

                        return $query->whereHas('segments', static function (Builder $segmentQuery) use ($values): void {
                            OwnerUiScope::apply($segmentQuery, includeGlobal: false)
                                ->whereKey($values);
                        });
                    })
                    ->multiple()
                    ->searchable()
                    ->native(false),

                Filter::make('recent')
                    ->label('New (Last 30 days)')
                    ->query(fn ($query) => $query->where('created_at', '>=', CarbonImmutable::now()->subDays(30))),
            ])
            ->actions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->using(static function (DeleteBulkAction $action, Collection | LazyCollection $records): void {
                        foreach ($records as $record) {
                            try {
                                if (! $record instanceof Customer || ! CustomerResource::canDelete($record) || ! app(IdentityApi::class)->deleteCustomer((string) $record->getKey())) {
                                    $action->reportBulkProcessingFailure();
                                }
                            } catch (Throwable $exception) {
                                $action->reportBulkProcessingFailure();
                                report($exception);
                            }
                        }
                    }),
                    BulkAction::make('opt_in_marketing')
                        ->label('Opt-In Marketing')
                        ->icon('heroicon-o-bell')
                        ->action(function (Collection $records): void {
                            $user = Filament::auth()->user();
                            abort_unless($user !== null, 403);

                            $records->each(function (Customer $record) use ($user): void {
                                Gate::forUser($user)->authorize('update', $record);
                                app(IdentityApi::class)->updateCustomer((string) $record->getKey(), ['accepts_marketing' => true]);
                            });
                        }),
                    BulkAction::make('opt_out_marketing')
                        ->label('Opt-Out Marketing')
                        ->icon('heroicon-o-bell-slash')
                        ->action(function (Collection $records): void {
                            $user = Filament::auth()->user();
                            abort_unless($user !== null, 403);

                            $records->each(function (Customer $record) use ($user): void {
                                Gate::forUser($user)->authorize('update', $record);
                                app(IdentityApi::class)->updateCustomer((string) $record->getKey(), ['accepts_marketing' => false]);
                            });
                        }),
                ]),
            ]);
    }

    /**
     * @param  array<mixed>  $values
     * @return array<string, string>
     */
    private static function segmentOptionsForValues(array $values): array
    {
        $values = array_values(array_filter($values));

        if ($values === []) {
            return [];
        }

        /** @var array<string, string> $options */
        $options = self::segmentOptionsQuery()
            ->whereKey($values)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();

        return $options;
    }

    /**
     * @return Builder<Model>
     */
    private static function segmentOptionsQuery(): Builder
    {
        $segmentModel = ModelClassGuard::assertModelClass(app(SegmentationApi::class)->segmentModelClass());

        return OwnerUiScope::apply($segmentModel::query(), includeGlobal: false);
    }
}

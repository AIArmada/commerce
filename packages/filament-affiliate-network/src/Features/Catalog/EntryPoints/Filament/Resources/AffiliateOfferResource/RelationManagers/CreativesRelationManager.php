<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferResource\RelationManagers;

use AIArmada\AffiliateNetwork\Data\CreativeType;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

final class CreativesRelationManager extends RelationManager
{
    protected static string $relationship = 'creatives';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return NetworkAdminAccess::allows();
    }

    public function form(Schema $schema): Schema
    {
        $imported = fn (?Model $record): bool => $record?->getAttribute('external_creative_id') !== null;

        return $schema->components([
            TextInput::make('name')->required()->maxLength(255)->disabled($imported),
            Select::make('type')->options(self::typeOptions())->required()->default(CreativeType::Banner->value)->disabled($imported),
            Textarea::make('description')->disabled($imported),
            SpatieMediaLibraryFileUpload::make('asset')->collection('creative_asset')
                ->label('Upload file')->hidden($imported)
                ->maxSize((int) ceil((int) config('media-library.max_file_size', 10485760) / 1024)),
            TextInput::make('destination_url')->url()->maxLength(2048)->disabled($imported),
            TextInput::make('width')->integer()->minValue(1)->maxValue(65535)->disabled($imported),
            TextInput::make('height')->integer()->minValue(1)->maxValue(65535)->disabled($imported),
            Textarea::make('html_code')->label('Template')->disabled($imported),
            Toggle::make('is_active')->default(true),
            TextInput::make('sort_order')->integer()->minValue(0)->default(0)->required(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withoutGlobalScope(ScopesByBelongsToOwner::class)->with('media'))
            ->defaultSort('sort_order')->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('type')
                    ->badge()
                    ->formatStateUsing(fn (CreativeType | string $state): string => $state instanceof CreativeType ? $state->label() : (CreativeType::tryFrom((string) $state)?->label() ?? (string) $state)),
                TextColumn::make('source')->badge()
                    ->state(fn (Model $record): string => $record->getAttribute('external_creative_id') !== null ? 'Imported' : 'Manual'),
                TextColumn::make('source_program')->label('Source program')
                    ->state(fn (Model $record): ?string => $record->getAttribute('external_creative_id') !== null
                        ? (string) $this->getOwnerRecord()->getAttribute('external_program_id') : null),
                TextColumn::make('asset')->state(fn (Model $record): ?string => app(CatalogApi::class)->creativeAssetUrl((string) $record->getKey()))
                    ->url(fn (?string $state): ?string => $state, shouldOpenInNewTab: true)->limit(40),
                IconColumn::make('is_active')->boolean(),
                TextColumn::make('sort_order')->sortable(),
            ])
            ->headerActions([
                CreateAction::make()->using(fn (array $data): Model => $this->saveCreative($data)),
            ])
            ->recordActions([
                EditAction::make()->using(fn (Model $record, array $data): Model => $this->saveCreative($data, $record)),
                DeleteAction::make()->visible(fn (Model $record): bool => $record->getAttribute('external_creative_id') === null)
                    ->using(fn (Model $record): bool => $this->deleteCreative($record)),
            ]);
    }

    /**
     * @return array<string, string>
     */
    private static function typeOptions(): array
    {
        $options = [];

        foreach (CreativeType::cases() as $type) {
            $options[$type->value] = $type->label();
        }

        return $options;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveCreative(array $data, ?Model $record = null): Model
    {
        return $this->withOfferOwner(function () use ($data, $record): Model {
            $offerId = (string) $this->getOwnerRecord()->getKey();
            $api = app(CatalogApi::class);

            if ($record !== null) {
                $creative = $api->updateCreative($offerId, (string) $record->getKey(), $data);

                return $this->relatedRecord($creative->id);
            }

            $creative = $api->createCreative($offerId, $data);

            return $this->relatedRecord($creative->id);
        });
    }

    private function deleteCreative(Model $record): bool
    {
        return $this->withOfferOwner(function () use ($record): bool {
            $offerId = (string) $this->getOwnerRecord()->getKey();

            return app(CatalogApi::class)->deleteCreative($offerId, (string) $record->getKey());
        });
    }

    private function relatedRecord(string $id): Model
    {
        $relationship = $this->getRelationship();

        if ($relationship instanceof Relation) {
            return $relationship->getQuery()->findOrFail($id);
        }

        return $relationship->findOrFail($id);
    }

    /**
     * Admin write context: the table lists creatives cross-tenant, while the
     * core actions re-query through the offer's owner scope.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    private function withOfferOwner(callable $callback): mixed
    {
        abort_unless(NetworkAdminAccess::allows(), 403);
        $offerId = (string) $this->getOwnerRecord()->getKey();

        $offer = app(CatalogApi::class)->findOfferUnscoped($offerId);

        $siteRecord = $offer === null
            ? null
            : app(SitesApi::class)->findByIdUnscoped($offer->siteId);
        $owner = $siteRecord === null
            ? null
            : OwnerContext::fromTypeAndId($siteRecord->ownerType, $siteRecord->ownerId);

        return OwnerContext::withOwner($owner, $callback);
    }
}

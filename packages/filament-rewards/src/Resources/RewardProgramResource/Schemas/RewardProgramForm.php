<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardProgramResource\Schemas;

use AIArmada\FilamentRewards\Queries\RewardProgramOwnerQuery;
use AIArmada\FilamentRewards\Support\RewardAdminPresenter;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class RewardProgramForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('family_key')
                ->label('Family key')
                ->helperText('Stable program family slug, 1–64 lowercase characters. Never changes after creation.')
                ->required()
                ->maxLength(64)
                ->regex('/^[a-z0-9][a-z0-9_\-]{0,63}$/'),
            TextInput::make('title')
                ->required()
                ->maxLength(191),
            Select::make('mode')
                ->options(RewardAdminPresenter::programModeOptions())
                ->required(),
            Select::make('owner_type')
                ->options(app(RewardProgramOwnerQuery::class)->options())
                ->default(static fn (): ?string => array_key_first(app(RewardProgramOwnerQuery::class)->options()))
                ->required()
                ->live()
                ->afterStateUpdated(static function (Set $set): void {
                    $set('owner_record_id', null);
                }),
            Select::make('owner_record_id')
                ->label('Owner')
                ->helperText('Search by name. Platform programs need no owner.')
                ->searchable()
                ->required(fn (Get $get): bool => $get('owner_type') !== 'platform')
                ->disabled(fn (Get $get): bool => $get('owner_type') === 'platform' || blank($get('owner_type')))
                ->getSearchResultsUsing(static fn (Get $get, ?string $search): array => app(RewardProgramOwnerQuery::class)->search(
                    (string) $get('owner_type'),
                    $search,
                ))
                ->getOptionLabelUsing(static fn (Get $get, mixed $value): ?string => app(RewardProgramOwnerQuery::class)->label(
                    (string) $get('owner_type'),
                    $value,
                )),
            Textarea::make('purpose')
                ->helperText('Explicit non-empty scope, e.g. the community this program serves.')
                ->required()
                ->maxLength(191)
                ->rows(2),
        ]);
    }
}

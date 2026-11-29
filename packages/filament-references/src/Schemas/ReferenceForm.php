<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Schemas;

use AIArmada\References\Enums\ReferencePartType;
use AIArmada\References\Enums\ReferenceRecordKind;
use AIArmada\References\Enums\ReferenceType;
use AIArmada\References\Models\Reference;
use AIArmada\References\Rules\Isbn;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

final class ReferenceForm
{
    public static function make(Schema $schema): Schema
    {
        $record = $schema->getRecord();
        $recordId = $record instanceof Reference ? $record->id : null;

        $sections = [
            Section::make('Bibliographic details')
                ->schema([
                    TextInput::make('title')->required()->maxLength(255),
                    Select::make('type')->options(self::typeOptions())->required(),
                    TextInput::make('publisher')->maxLength(255),
                    TextInput::make('year')->integer()->minValue(-3000)->maxValue(CarbonImmutable::now()->year + 5),
                    TextInput::make('isbn')->label('ISBN')->maxLength(30)->rule(new Isbn),
                    TextInput::make('language')->maxLength(10),
                    TextInput::make('url')->label('URL')->url()->maxLength(255),
                    Textarea::make('description')->columnSpanFull(),
                ])->columns(2),
            Section::make('Hierarchy')
                ->schema([
                    Select::make('record_kind')
                        ->options(self::kindOptions())
                        ->default(ReferenceRecordKind::Work->value)
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (mixed $state, callable $set): void {
                            $set('parent_id', null);

                            if ($state !== ReferenceRecordKind::Edition->value) {
                                $set('edition_number', null);
                                $set('edition_label', null);
                            }
                        }),
                    Select::make('parent_id')
                        ->label('Parent reference')
                        ->searchable()
                        ->required(fn (callable $get): bool => $get('record_kind') !== ReferenceRecordKind::Work->value)
                        ->rule('uuid')
                        ->getSearchResultsUsing(fn (string $search, callable $get): array => self::parentQuery($get('record_kind'), $recordId)
                            ->where('title', 'like', '%' . mb_substr($search, 0, 255) . '%')
                            ->orderBy('title')
                            ->limit(50)
                            ->pluck('title', 'id')
                            ->all())
                        ->getOptionLabelUsing(fn (mixed $value, callable $get): ?string => is_string($value) && Str::isUuid($value)
                            ? self::parentQuery($get('record_kind'), $recordId)->whereKey($value)->value('title')
                            : null)
                        ->helperText('Works have no parent. Editions belong to works; parts belong to works or editions.'),
                    TextInput::make('edition_number')->integer()->minValue(1)->maxValue(2147483647),
                    TextInput::make('edition_label')->maxLength(255),
                ])->columns(2),
            Section::make('Citation parts')
                ->schema([
                    Repeater::make('reference_parts')
                        ->schema([
                            Select::make('type')
                                ->options(self::partOptions())
                                ->required()
                                ->distinct()
                                ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                            TextInput::make('value')->required()->maxLength(1000),
                        ])
                        ->columns(2)
                        ->defaultItems(0)
                        ->dehydrateStateUsing(fn (?array $state): array => array_values($state ?? []))
                        ->columnSpanFull(),
                ]),
        ];

        if (config('filament-references.features.media', true)) {
            $sections[] = Section::make('Media')
                ->schema([
                    SpatieMediaLibraryFileUpload::make('front_cover')
                        ->collection('front_cover')
                        ->image()
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp']),
                    SpatieMediaLibraryFileUpload::make('back_cover')
                        ->collection('back_cover')
                        ->image()
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp']),
                    SpatieMediaLibraryFileUpload::make('gallery')
                        ->collection('gallery')
                        ->multiple()
                        ->image()
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                        ->columnSpanFull(),
                ])->columns(2);
        }

        return $schema->components($sections);
    }

    /** @return Builder<Reference> */
    public static function parentQuery(mixed $kind, ?string $recordId = null): Builder
    {
        $kind = $kind instanceof ReferenceRecordKind ? $kind->value : $kind;
        $kinds = match ($kind) {
            ReferenceRecordKind::Edition->value => [ReferenceRecordKind::Work->value],
            ReferenceRecordKind::Part->value => [ReferenceRecordKind::Work->value, ReferenceRecordKind::Edition->value],
            default => [],
        };

        return Reference::query()
            ->whereIn('record_kind', $kinds)
            ->when($recordId !== null, fn (Builder $query): Builder => $query->whereKeyNot($recordId));
    }

    /** @return array<string, string> */
    public static function typeOptions(): array
    {
        return collect(ReferenceType::cases())->mapWithKeys(fn (ReferenceType $type): array => [$type->value => $type->label()])->all();
    }

    /** @return array<string, string> */
    public static function kindOptions(): array
    {
        return collect(ReferenceRecordKind::cases())->mapWithKeys(fn (ReferenceRecordKind $kind): array => [$kind->value => $kind->name])->all();
    }

    /** @return array<string, string> */
    public static function partOptions(): array
    {
        return collect(ReferencePartType::cases())->mapWithKeys(fn (ReferencePartType $type): array => [$type->value => $type->label()])->all();
    }
}

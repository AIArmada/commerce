<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Schemas;

use AIArmada\FilamentReferences\Actions\ManageReferenceContributors;
use AIArmada\FilamentReferences\Support\ReferencePresentation;
use AIArmada\References\Enums\ReferenceContributorRole;
use AIArmada\References\Enums\ReferencePartType;
use AIArmada\References\Enums\ReferenceRecordKind;
use AIArmada\References\Enums\ReferenceStatus;
use AIArmada\References\Enums\ReferenceType;
use AIArmada\References\Models\Reference;
use AIArmada\References\Models\ReferenceContributor;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\SpatieMediaLibraryImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

final class ReferenceInfolist
{
    public static function make(Schema $schema): Schema
    {
        $sections = [
            Section::make('Bibliographic details')
                ->schema([
                    TextEntry::make('title'),
                    TextEntry::make('slug'),
                    TextEntry::make('type')->badge()->formatStateUsing(fn (mixed $state): string => ReferencePresentation::label(ReferenceType::class, $state)),
                    TextEntry::make('status')->badge()->formatStateUsing(fn (mixed $state): string => ReferencePresentation::label(ReferenceStatus::class, $state))->color(fn (mixed $state): string => ReferencePresentation::statusColor($state)),
                    TextEntry::make('record_kind')->badge()->formatStateUsing(fn (mixed $state): string => ReferencePresentation::label(ReferenceRecordKind::class, $state)),
                    TextEntry::make('parent.title')->label('Parent')->placeholder('None'),
                    TextEntry::make('edition_number')->placeholder('—'),
                    TextEntry::make('edition_label')->placeholder('—'),
                    TextEntry::make('publisher')->placeholder('—'),
                    TextEntry::make('year')->placeholder('—'),
                    TextEntry::make('isbn')->label('ISBN')->placeholder('—'),
                    TextEntry::make('language')->placeholder('—'),
                    TextEntry::make('url')->label('URL')->placeholder('—'),
                    TextEntry::make('published_at')->dateTime()->placeholder('—'),
                    TextEntry::make('description')->columnSpanFull()->placeholder('—'),
                ])->columns(2),
            Section::make('Citation parts')
                ->schema([
                    RepeatableEntry::make('reference_parts')
                        ->schema([
                            TextEntry::make('type')->formatStateUsing(fn (mixed $state): string => ReferencePresentation::label(ReferencePartType::class, $state)),
                            TextEntry::make('value'),
                        ])->columns(2),
                ]),
            Section::make('Contributors')
                ->schema([
                    RepeatableEntry::make('contributors')
                        ->schema([
                            TextEntry::make('role')->badge()->formatStateUsing(fn (mixed $state): string => ReferencePresentation::label(ReferenceContributorRole::class, $state)),
                            TextEntry::make('contributor_type')->formatStateUsing(fn (string $state): string => ManageReferenceContributors::types()[$state] ?? $state),
                            TextEntry::make('contributor_id'),
                        ])->columns(3),
                    TextEntry::make('effective_authors')
                        ->label('Effective author identities')
                        ->state(fn (Reference $record): array => self::effectiveAuthorIdentities($record))
                        ->listWithLineBreaks()
                        ->placeholder('None'),
                ]),
        ];

        if (config('filament-references.features.media', true)) {
            $sections[] = Section::make('Media')
                ->schema([
                    SpatieMediaLibraryImageEntry::make('front_cover')->collection('front_cover')->disk((string) config('references.media.disk', 'public')),
                    SpatieMediaLibraryImageEntry::make('back_cover')->collection('back_cover')->disk((string) config('references.media.disk', 'public')),
                    SpatieMediaLibraryImageEntry::make('gallery')->collection('gallery')->disk((string) config('references.media.disk', 'public')),
                ])->columns(2);
        }

        return $schema->components($sections);
    }

    /** @return list<string> */
    public static function effectiveAuthorIdentities(Reference $record): array
    {
        $contributors = $record->record_kind === ReferenceRecordKind::Work
            ? $record->loadMissing('contributors')->contributors->where('role', ReferenceContributorRole::Author)
            : $record->effectiveContributorReference()->contributorsForRole(ReferenceContributorRole::Author)->get();
        $types = ManageReferenceContributors::types();

        return array_values($contributors->map(fn (ReferenceContributor $link): string => ($types[$link->contributor_type] ?? $link->contributor_type) . ': ' . $link->contributor_id)->all());
    }
}

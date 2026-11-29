<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Schemas;

use AIArmada\References\Enums\ReferenceContributorRole;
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
                    TextEntry::make('type')->badge(),
                    TextEntry::make('status')->badge(),
                    TextEntry::make('record_kind')->badge(),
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
                            TextEntry::make('type'),
                            TextEntry::make('value'),
                        ])->columns(2),
                ]),
            Section::make('Contributors')
                ->schema([
                    RepeatableEntry::make('contributors')
                        ->schema([
                            TextEntry::make('role')->badge(),
                            TextEntry::make('contributor_type'),
                            TextEntry::make('contributor_id'),
                        ])->columns(3),
                    TextEntry::make('effective_authors')
                        ->label('Effective author identities')
                        ->state(fn (Reference $record): array => $record->effectiveContributorReference()->contributorsForRole(ReferenceContributorRole::Author)->get()
                            ->map(fn (ReferenceContributor $link): string => $link->contributor_type . ': ' . $link->contributor_id)
                            ->all())
                        ->listWithLineBreaks()
                        ->placeholder('None'),
                ]),
        ];

        if (config('filament-references.features.media', true)) {
            $sections[] = Section::make('Media')
                ->schema([
                    SpatieMediaLibraryImageEntry::make('front_cover')->collection('front_cover'),
                    SpatieMediaLibraryImageEntry::make('back_cover')->collection('back_cover'),
                    SpatieMediaLibraryImageEntry::make('gallery')->collection('gallery'),
                ])->columns(2);
        }

        return $schema->components($sections);
    }
}

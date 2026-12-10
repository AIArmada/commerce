<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Resources\CompanyStatementResource\Schemas;

use AIArmada\Chip\Features\Statements\Api\CompanyStatementOperations;
use Carbon\CarbonImmutable;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

final class CompanyStatementInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Statement Information')
                ->icon(Heroicon::OutlinedDocumentText)
                ->schema([
                    Grid::make(3)
                        ->schema([
                            TextEntry::make('id')
                                ->label('Statement ID')
                                ->copyable()
                                ->weight(FontWeight::Bold),

                            TextEntry::make('status')
                                ->label('Status')
                                ->badge()
                                ->formatStateUsing(fn ($state): string => ucfirst($state ?? 'unknown'))
                                ->color(fn (Model $record): string => app(CompanyStatementOperations::class)->companyStatementStatusColor($record->getAttribute('status') !== null ? (string) $record->getAttribute('status') : null)),

                            IconEntry::make('is_test')
                                ->label('Test Mode')
                                ->boolean()
                                ->trueIcon(Heroicon::OutlinedBeaker)
                                ->falseIcon(Heroicon::OutlinedCheckBadge)
                                ->trueColor('warning')
                                ->falseColor('success'),
                        ]),
                ]),

            Section::make('Statement Period')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->schema([
                    Grid::make(2)
                        ->schema([
                            TextEntry::make('began_on')
                                ->label('Period Start')
                                ->formatStateUsing(fn (Model $record): string => self::companyStatementDate($record->getAttribute('began_on') !== null ? (int) $record->getAttribute('began_on') : null, 'F j, Y', 'Not set')),

                            TextEntry::make('finished_on')
                                ->label('Period End')
                                ->formatStateUsing(fn (Model $record): string => self::companyStatementDate($record->getAttribute('finished_on') !== null ? (int) $record->getAttribute('finished_on') : null, 'F j, Y', 'Not set')),
                        ]),
                ]),

            Section::make('Timestamps')
                ->icon(Heroicon::OutlinedClock)
                ->collapsible()
                ->collapsed()
                ->schema([
                    Grid::make(2)
                        ->schema([
                            TextEntry::make('created_on')
                                ->label('Requested At')
                                ->formatStateUsing(fn (Model $record): string => self::companyStatementDate($record->getAttribute('created_on') !== null ? (int) $record->getAttribute('created_on') : null, 'F j, Y g:i A', 'Unknown')),

                            TextEntry::make('updated_on')
                                ->label('Last Updated')
                                ->formatStateUsing(fn (Model $record): string => self::companyStatementDate($record->getAttribute('updated_on') !== null ? (int) $record->getAttribute('updated_on') : null, 'F j, Y g:i A', 'Unknown')),
                        ]),

                    Grid::make(2)
                        ->schema([
                            TextEntry::make('created_at')
                                ->label('Created (Local)')
                                ->dateTime(),

                            TextEntry::make('updated_at')
                                ->label('Updated (Local)')
                                ->dateTime(),
                        ]),
                ]),
        ]);
    }

    private static function companyStatementDate(?int $timestamp, string $format, string $fallback): string
    {
        return $timestamp !== null ? CarbonImmutable::createFromTimestampUTC($timestamp)->format($format) : $fallback;
    }
}

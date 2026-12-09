<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateConversionResource\Schemas;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateReportingReader;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use BackedEnum;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Illuminate\Database\Eloquent\Model;
use Stringable;

final class AffiliateConversionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Cart Integration')
                ->schema([
                    Grid::make(3)->schema([
                        TextEntry::make('external_reference')
                            ->label('Reference')
                            ->placeholder('—')
                            ->weight(FontWeight::SemiBold)
                            ->copyable(),
                        TextEntry::make('subject_key')
                            ->label('Subject Identifier')
                            ->placeholder('—'),
                        TextEntry::make('subject_instance')
                            ->label('Subject Instance')
                            ->placeholder('—'),
                    ]),
                ]),

            Section::make('Subject')
                ->schema([
                    Grid::make(2)->schema([
                        TextEntry::make('subject_type')
                            ->label('Subject Type')
                            ->placeholder('—'),
                        TextEntry::make('subject_title_snapshot')
                            ->label('Subject Title')
                            ->placeholder('—'),
                    ]),
                ])
                ->collapsed(),

            Section::make('Affiliate')
                ->schema([
                    Grid::make(3)->schema([
                        TextEntry::make('affiliate_name')
                            ->state(fn (Model $record): ?string => app(AffiliateReportingReader::class)->nameFor(
                                (string) $record->getAttribute('affiliate_id'),
                                is_string($record->getAttribute('owner_type')) ? $record->getAttribute('owner_type') : null,
                                is_string($record->getAttribute('owner_id')) ? $record->getAttribute('owner_id') : null,
                                spl_object_id($record->getConnection()),
                            ))
                            ->label('Affiliate Name')
                            ->placeholder('—'),
                        TextEntry::make('affiliate_code')
                            ->label('Affiliate Code')
                            ->badge()
                            ->color('info'),
                        TextEntry::make('voucher_code')
                            ->label('Voucher Code')
                            ->placeholder('—')
                            ->badge()
                            ->color('success'),
                    ]),
                ]),

            Section::make('Conversion Identity')
                ->schema([
                    Grid::make(3)->schema([
                        TextEntry::make('conversion_type')->label('Type')->badge()->placeholder('—'),
                        TextEntry::make('event_type')->label('Event')->badge(),
                        TextEntry::make('parent_conversion_id')->label('Original Conversion')->copyable()->placeholder('—'),
                    ]),
                ]),

            Section::make('Amounts')
                ->schema([
                    Grid::make(4)->schema([
                        TextEntry::make('subtotal_minor')
                            ->label('Subtotal')
                            ->formatStateUsing(fn ($state, $record): string => MoneyFormatter::formatMinor((int) $state, $record->commission_currency ?? config('affiliates.currency.default', 'MYR')))
                            ->weight(FontWeight::SemiBold),

                        TextEntry::make('value_minor')
                            ->label('Value')
                            ->formatStateUsing(fn ($state, $record): string => MoneyFormatter::formatMinor((int) $state, $record->commission_currency ?? config('affiliates.currency.default', 'MYR')))
                            ->weight(FontWeight::SemiBold),

                        TextEntry::make('commission_minor')
                            ->label('Commission')
                            ->formatStateUsing(fn ($state, $record): string => MoneyFormatter::formatMinor((int) $state, $record->commission_currency ?? config('affiliates.currency.default', 'MYR')))
                            ->badge()
                            ->color(fn (Model $record): string => (int) $record->getAttribute('commission_minor') < 0 ? 'danger' : 'success')
                            ->weight(FontWeight::Bold),

                        TextEntry::make('commission_currency')
                            ->label('Currency'),
                    ]),
                ]),

            Section::make('Status & Dates')
                ->schema([
                    Grid::make(4)->schema([
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->color(fn ($state): string => $state === null ? 'gray' : app(ConversionAdministration::class)->conversionStatusColor(self::statusString($state)))
                            ->formatStateUsing(fn ($state): string => $state === null ? '—' : app(ConversionAdministration::class)->conversionStatusLabel(self::statusString($state))),

                        TextEntry::make('occurred_at')
                            ->label('Occurred At')
                            ->dateTime()
                            ->placeholder('—'),

                        TextEntry::make('approved_at')
                            ->label('Approved At')
                            ->dateTime()
                            ->placeholder('—'),

                        TextEntry::make('created_at')
                            ->label('Created At')
                            ->dateTime(),
                    ]),
                ]),

            Section::make('Metadata')
                ->schema([
                    TextEntry::make('metadata')
                        ->label('Metadata')
                        ->formatStateUsing(fn ($state): string => $state ? json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) : '—')
                        ->prose()
                        ->markdown(),
                ])
                ->collapsed(),
        ]);
    }

    private static function statusString(mixed $state): string
    {
        if ($state instanceof BackedEnum) {
            return (string) $state->value;
        }

        return is_scalar($state) ? (string) $state : ($state instanceof Stringable ? (string) $state : '');
    }
}

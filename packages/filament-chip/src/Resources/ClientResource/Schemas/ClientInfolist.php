<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Resources\ClientResource\Schemas;

use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

final class ClientInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Client Summary')
                ->schema([
                    Grid::make(3)
                        ->schema([
                            TextEntry::make('full_name')
                                ->label('Name')
                                ->icon(Heroicon::OutlinedUserCircle)
                                ->weight(FontWeight::SemiBold)
                                ->placeholder('—'),
                            TextEntry::make('email')
                                ->label('Email')
                                ->icon(Heroicon::OutlinedEnvelope)
                                ->copyable()
                                ->placeholder('—'),
                            TextEntry::make('phone')
                                ->label('Phone')
                                ->icon(Heroicon::OutlinedPhone)
                                ->placeholder('—'),
                        ]),
                    Grid::make(3)
                        ->schema([
                            TextEntry::make('personal_code')
                                ->label('Personal Code')
                                ->icon(Heroicon::OutlinedIdentification)
                                ->placeholder('—'),
                            TextEntry::make('created_on')
                                ->label('Created')
                                ->dateTime(config('filament-chip.tables.created_on_format', 'Y-m-d H:i:s'))
                                ->icon(Heroicon::OutlinedClock)
                                ->placeholder('—'),
                            TextEntry::make('updated_on')
                                ->label('Updated')
                                ->dateTime(config('filament-chip.tables.updated_on_format', 'Y-m-d H:i:s'))
                                ->icon(Heroicon::OutlinedClock)
                                ->placeholder('—'),
                        ]),
                ]),

            Section::make('Addresses')
                ->schema([
                    self::inlineLabelledFieldset('Billing')
                        ->schema([
                            TextEntry::make('street_address')
                                ->label('Street')
                                ->placeholder('—'),
                            TextEntry::make('city')
                                ->label('City')
                                ->placeholder('—'),
                            TextEntry::make('state')
                                ->label('State')
                                ->placeholder('—'),
                            TextEntry::make('zip_code')
                                ->label('Postal Code')
                                ->placeholder('—'),
                            TextEntry::make('country')
                                ->label('Country')
                                ->badge()
                                ->formatStateUsing(fn (?string $state): ?string => $state !== null && $state !== '' && $state !== '0' ? mb_strtoupper($state) : null)
                                ->placeholder('—'),
                        ]),
                    self::inlineLabelledFieldset('Shipping')
                        ->schema([
                            TextEntry::make('shipping_street_address')
                                ->label('Street')
                                ->placeholder('—'),
                            TextEntry::make('shipping_city')
                                ->label('City')
                                ->placeholder('—'),
                            TextEntry::make('shipping_state')
                                ->label('State')
                                ->placeholder('—'),
                            TextEntry::make('shipping_zip_code')
                                ->label('Postal Code')
                                ->placeholder('—'),
                            TextEntry::make('shipping_country')
                                ->label('Country')
                                ->badge()
                                ->formatStateUsing(fn (?string $state): ?string => $state !== null && $state !== '' && $state !== '0' ? mb_strtoupper($state) : null)
                                ->placeholder('—'),
                        ])
                        ->visible(fn (Model $record): bool => filled(array_filter([
                            $record->getAttribute('shipping_street_address'),
                            $record->getAttribute('shipping_city'),
                            $record->getAttribute('shipping_state'),
                            $record->getAttribute('shipping_zip_code'),
                            $record->getAttribute('shipping_country'),
                        ]))),
                ]),

            Section::make('Company & Banking')
                ->schema([
                    self::inlineLabelledFieldset('Company Profile')
                        ->schema([
                            TextEntry::make('legal_name')
                                ->label('Legal Name')
                                ->placeholder('—'),
                            TextEntry::make('brand_name')
                                ->label('Brand Name')
                                ->placeholder('—'),
                            TextEntry::make('registration_number')
                                ->label('Registration #')
                                ->placeholder('—'),
                            TextEntry::make('tax_number')
                                ->label('Tax #')
                                ->placeholder('—'),
                        ])
                        ->visible(fn (Model $record): bool => filled(array_filter([
                            $record->getAttribute('legal_name'),
                            $record->getAttribute('brand_name'),
                            $record->getAttribute('registration_number'),
                            $record->getAttribute('tax_number'),
                        ]))),
                    self::inlineLabelledFieldset('Banking')
                        ->schema([
                            TextEntry::make('bank_account')
                                ->label('Bank Account')
                                ->copyable()
                                ->placeholder('—'),
                            TextEntry::make('bank_code')
                                ->label('Bank Code')
                                ->placeholder('—'),
                        ])
                        ->visible(fn (Model $record): bool => filled(array_filter([
                            $record->getAttribute('bank_account'),
                            $record->getAttribute('bank_code'),
                        ]))),
                ])
                ->collapsible(),

            Section::make('Notification Emails')
                ->schema([
                    TextEntry::make('cc')
                        ->label('CC')
                        ->icon(Heroicon::OutlinedEnvelope)
                        ->formatStateUsing(fn ($state): ?string => self::formatEmails($state))
                        ->placeholder('—'),
                    TextEntry::make('bcc')
                        ->label('BCC')
                        ->icon(Heroicon::OutlinedEnvelope)
                        ->formatStateUsing(fn ($state): ?string => self::formatEmails($state))
                        ->placeholder('—'),
                ])
                ->collapsible()
                ->collapsed(fn (Model $record): bool => array_filter([
                    $record->getAttribute('cc'),
                    $record->getAttribute('bcc'),
                ]) === []),
        ]);
    }

    private static function formatEmails(mixed $emails): ?string
    {
        if ($emails === null || $emails === '') {
            return null;
        }

        if (is_string($emails)) {
            $decoded = json_decode($emails, true);

            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $emails = $decoded;
            } else {
                $emails = preg_split('/\s*,\s*/', $emails) ?: [];
            }
        }

        if (! is_array($emails)) {
            return null;
        }

        return Collection::make($emails)
            ->filter(fn (?string $email): bool => filled($email))
            ->map(fn (string $email): string => mb_trim($email))
            ->implode(', ');
    }

    private static function inlineLabelledFieldset(string $label): Fieldset
    {
        return Fieldset::make($label)
            ->columns(2)
            ->extraAttributes([
                'class' => 'gap-x-8',
            ]);
    }
}

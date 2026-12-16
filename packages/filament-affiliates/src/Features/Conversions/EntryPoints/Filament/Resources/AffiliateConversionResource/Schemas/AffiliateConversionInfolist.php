<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateConversionResource\Schemas;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateReportingReader;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;

final class AffiliateConversionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Source reference')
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
                            ->state(fn (AffiliateConversion $record): ?string => app(AffiliateReportingReader::class)->nameFor(
                                $record->affiliate_id,
                                $record->owner_type,
                                $record->owner_id,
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
                        TextEntry::make('origin')->label('Source')->placeholder('—'),
                        TextEntry::make('source_scope')->label('Source scope')->copyable()->placeholder('—'),
                        TextEntry::make('payer_reference')->label('Payer')->copyable()->placeholder('—'),
                    ]),
                ]),

            Section::make('Commercial obligation')
                ->visible(fn (AffiliateConversion $record): bool => $record->accepted_external_leg_id !== null || $record->participation_grant_id !== null)
                ->schema([
                    Grid::make(2)->schema([
                        TextEntry::make('participation_grant_id')->label('Participation Grant')->copyable()->placeholder('—'),
                        TextEntry::make('accepted_external_leg_id')->label('Accepted Commercial Leg')->copyable(),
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
                            ->color(fn (AffiliateConversion $record): string => $record->commission_minor < 0 ? 'danger' : 'success')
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
                            ->color(fn ($state): string => $state === null ? 'gray' : ConversionStatus::fromString($state)->color())
                            ->formatStateUsing(fn ($state): string => $state === null ? '—' : ConversionStatus::fromString($state)->label()),

                        TextEntry::make('occurred_at')
                            ->label('Occurred At')
                            ->dateTime()
                            ->placeholder('—'),

                        TextEntry::make('approved_at')
                            ->label('Approved At')
                            ->dateTime()
                            ->placeholder('—'),

                        TextEntry::make('qualified_at')
                            ->label('Qualified At')
                            ->dateTime()
                            ->placeholder('—'),

                        TextEntry::make('mature_at')
                            ->label('Matures At')
                            ->dateTime()
                            ->placeholder('—'),

                        TextEntry::make('created_at')
                            ->label('Created At')
                            ->dateTime(),
                    ]),
                ]),

            Section::make('Order lines')
                ->visible(fn (AffiliateConversion $record): bool => $record->lines->isNotEmpty())
                ->schema([
                    RepeatableEntry::make('lines')
                        ->label('Lines')
                        ->schema([
                            TextEntry::make('sku')->label('SKU')->placeholder('—'),
                            TextEntry::make('quantity')->label('Qty'),
                            TextEntry::make('basis_minor')->label('Basis'),
                            TextEntry::make('commission_minor')->label('Commission'),
                            TextEntry::make('is_eligible')->label('Eligible')->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No'),
                            TextEntry::make('exclusion_reason')->label('Exclusion')->placeholder('—'),
                        ])
                        ->columns(6),
                ])
                ->collapsed(),

            Section::make('Commission decision')
                ->visible(fn (AffiliateConversion $record): bool => $record->decision !== null)
                ->schema([
                    Grid::make(3)->schema([
                        TextEntry::make('decision.attribution_reason')->label('Attribution')->placeholder('—'),
                        TextEntry::make('decision.basis_minor')->label('Decision Basis'),
                        TextEntry::make('decision.replay_hash')->label('Replay Hash')->copyable()->placeholder('—'),
                        TextEntry::make('program_policy_version_id')->label('Policy Version')->copyable()->placeholder('—'),
                        TextEntry::make('customer_assignment_id')->label('Customer Assignment')->copyable()->placeholder('—'),
                        TextEntry::make('budget_committed_minor')->label('Budget Committed'),
                    ]),
                ])
                ->collapsed(),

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
}

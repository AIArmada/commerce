<?php

declare(strict_types=1);

namespace AIArmada\FilamentOrders\Resources\OrderResource\Schemas;

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\Orders\Models\Order;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

class OrderInfolist
{
    /**
     * @return array<int, Section>
     */
    public static function schema(): array
    {
        return [
            Section::make('Order Details')
                ->schema([
                    TextEntry::make('order_number')
                        ->label('Order Number')
                        ->copyable()
                        ->weight('bold'),

                    TextEntry::make('status')
                        ->label('Status')
                        ->badge()
                        ->formatStateUsing(fn ($state) => $state?->label() ?? 'Unknown')
                        ->color(fn ($state) => match ($state?->color() ?? 'gray') {
                            'success' => 'success',
                            'warning' => 'warning',
                            'danger' => 'danger',
                            'info' => 'info',
                            'primary' => 'primary',
                            default => 'gray',
                        }),

                    TextEntry::make('created_at')
                        ->label('Order Date')
                        ->dateTime('d M Y H:i'),

                    TextEntry::make('paid_at')
                        ->label('Paid At')
                        ->dateTime('d M Y H:i')
                        ->placeholder('Not paid'),
                ])
                ->columns(4),

            Section::make('Customer')
                ->schema([
                    TextEntry::make('customer_name')
                        ->label('Name')
                        ->state(function (Order $record): ?string {
                            $customer = $record->customer;

                            if ($customer === null) {
                                return null;
                            }

                            $name = method_exists($customer, 'getFullNameAttribute')
                                ? $customer->getAttribute('full_name')
                                : ($customer->getAttributes()['name'] ?? null);

                            return is_string($name) && $name !== '' ? $name : null;
                        })
                        ->placeholder('Guest'),

                    TextEntry::make('customer_email')
                        ->label('Email')
                        ->state(function (Order $record): ?string {
                            $customer = $record->customer;

                            if ($customer === null) {
                                return null;
                            }

                            $contactMethods = $customer->getRelationValue('contactMethods');

                            if ($contactMethods instanceof Collection) {
                                $contact = $contactMethods
                                    ->where('type', 'email')
                                    ->sortByDesc('is_primary')
                                    ->first();

                                if ($contact instanceof Model) {
                                    $value = $contact->getAttribute('normalized_value') ?? $contact->getAttribute('value');

                                    if (is_string($value) && $value !== '') {
                                        return $value;
                                    }
                                }
                            }

                            $attributes = $customer->getAttributes();

                            return is_string($attributes['email'] ?? null) ? $attributes['email'] : null;
                        })
                        ->placeholder('-'),
                ])
                ->columns(2),

            Section::make('Addresses')
                ->schema([
                    TextEntry::make('billing_address')
                        ->label('Billing Address')
                        ->getStateUsing(fn (Order $record): ?HtmlString => self::formatAddress($record->primaryAddress('billing')))
                        ->placeholder('Not provided')
                        ->html(),

                    TextEntry::make('shipping_address')
                        ->label('Shipping Address')
                        ->getStateUsing(fn (Order $record): ?HtmlString => self::formatAddress($record->primaryAddress('shipping')))
                        ->placeholder('Not provided')
                        ->html(),
                ])
                ->columns(2),

            Section::make('Order Totals')
                ->schema([
                    TextEntry::make('subtotal')
                        ->label('Subtotal')
                        ->formatStateUsing(fn (int $state, Order $record): string => MoneyFormatter::formatMinor($state, $record->currency)),

                    TextEntry::make('discount_total')
                        ->label('Discount')
                        ->formatStateUsing(fn (int $state, Order $record): string => MoneyFormatter::formatMinor($state, $record->currency))
                        ->visible(fn ($record) => $record->discount_total > 0),

                    TextEntry::make('shipping_total')
                        ->label('Shipping')
                        ->formatStateUsing(fn (int $state, Order $record): string => MoneyFormatter::formatMinor($state, $record->currency)),

                    TextEntry::make('tax_total')
                        ->label('Tax')
                        ->formatStateUsing(fn (int $state, Order $record): string => MoneyFormatter::formatMinor($state, $record->currency)),

                    TextEntry::make('grand_total')
                        ->label('Grand Total')
                        ->formatStateUsing(fn (int $state, Order $record): string => MoneyFormatter::formatMinor($state, $record->currency))
                        ->weight('bold')
                        ->size('lg'),
                ])
                ->columns(3),

            Section::make('Notes')
                ->schema([
                    TextEntry::make('notes')
                        ->label('Customer Notes')
                        ->placeholder('No notes'),

                    TextEntry::make('internal_notes')
                        ->label('Internal Notes')
                        ->placeholder('No internal notes'),
                ])
                ->columns(2)
                ->collapsible(),
        ];
    }

    private static function formatAddress(?Address $address): ?HtmlString
    {
        if ($address === null) {
            return null;
        }

        $metadata = $address->metadata;
        $contact = is_array($metadata)
            && is_array($metadata[Order::ADDRESS_CONTACT_METADATA_KEY] ?? null)
            ? $metadata[Order::ADDRESS_CONTACT_METADATA_KEY]
            : [];
        $hasText = static fn (mixed $value): bool => is_string($value) && $value !== '';
        $name = mb_trim(implode(' ', array_filter([
            $contact['first_name'] ?? null,
            $contact['last_name'] ?? null,
        ], $hasText)));
        $locality = implode(', ', array_filter([
            $address->city,
            $address->state,
        ], $hasText));
        $location = mb_trim(implode(' ', array_filter([
            $locality,
            $address->postcode,
        ], $hasText)));

        $lines = array_filter([
            $name,
            is_string($contact['company'] ?? null) ? $contact['company'] : null,
            $address->line1,
            $address->line2,
            $location,
            $address->country_code ?? $address->country,
            is_string($contact['phone'] ?? null) ? $contact['phone'] : null,
        ], $hasText);

        if ($lines === []) {
            return null;
        }

        return new HtmlString(nl2br(e(implode("\n", $lines))));
    }
}

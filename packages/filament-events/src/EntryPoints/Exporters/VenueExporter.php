<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\EntryPoints\Exporters;

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\Events\Features\Venues\Models\Venue;
use AIArmada\Events\Platform\ModelResolver;
use Carbon\CarbonImmutable;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphMany;

final class VenueExporter extends Exporter
{
    /**
     * @return class-string<Venue>
     */
    public static function getModel(): string
    {
        /** @var class-string<Venue> $model */
        $model = ModelResolver::venueClass();

        return $model;
    }

    /**
     * @param  Builder<Venue>  $query
     * @return Builder<Venue>
     */
    public static function modifyQuery(Builder $query): Builder
    {
        return $query->with([
            'addresses',
            'contactMethods' => static fn (MorphMany $relation): MorphMany => $relation
                ->whereIn('type', ['phone', 'email'])
                ->whereNotNull('normalized_value')
                ->where('is_primary', true)
                ->orderBy('sort_order'),
        ]);
    }

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('name'),
            ExportColumn::make('venue_type'),
            ExportColumn::make('line1')
                ->state(static fn (Venue $record): ?string => static::address($record)?->line1),
            ExportColumn::make('city')
                ->state(static fn (Venue $record): ?string => static::address($record)?->city),
            ExportColumn::make('state')
                ->state(static fn (Venue $record): ?string => static::address($record)?->state),
            ExportColumn::make('country_code')
                ->label('Country')
                ->state(static fn (Venue $record): ?string => static::address($record)?->country_code),
            ExportColumn::make('status'),
            ExportColumn::make('phone')
                ->state(static fn (Venue $record): ?string => static::contactValue($record, 'phone')),
            ExportColumn::make('email')
                ->state(static fn (Venue $record): ?string => static::contactValue($record, 'email')),
            ExportColumn::make('created_at'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your venue export has completed and ' . number_format($export->successful_rows) . ' ' . str('row')->plural($export->successful_rows) . ' exported.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' ' . number_format($failedRowsCount) . ' ' . str('row')->plural($failedRowsCount) . ' failed to export.';
        }

        return $body;
    }

    public static function contactValue(Venue $venue, string $type): ?string
    {
        if (! $venue->relationLoaded('contactMethods')) {
            return match ($type) {
                'phone' => $venue->phone,
                'email' => $venue->email,
                default => null,
            };
        }

        $contacts = $venue->getRelation('contactMethods');

        if (! $contacts instanceof Collection) {
            return null;
        }

        $now = CarbonImmutable::now();
        $contact = $contacts->first(static function ($contact) use ($type, $now): bool {
            return $contact instanceof ContactMethod
                && $contact->type === $type
                && $contact->is_primary
                && $contact->normalized_value !== null
                && ($contact->valid_from === null || $contact->valid_from->lessThanOrEqualTo($now))
                && ($contact->valid_until === null || $contact->valid_until->greaterThanOrEqualTo($now));
        });

        if (! $contact instanceof ContactMethod) {
            return null;
        }

        $value = mb_trim($contact->normalized_value ?? $contact->value);

        return $value === '' ? null : $value;
    }

    private static function address(Venue $venue): ?Address
    {
        return $venue->primaryAddress();
    }
}

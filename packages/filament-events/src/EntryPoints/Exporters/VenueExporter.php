<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\EntryPoints\Exporters;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Features\Venues\Api\VenueAddressData;
use AIArmada\Events\Features\Venues\Api\VenuesApi;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

final class VenueExporter extends Exporter
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(VenuesApi::class)->venueModelClass());
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function modifyQuery(Builder $query): Builder
    {
        return $query->with([
            'addresses',
            'contactMethods' => static fn (Relation $relation): Relation => $relation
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
                ->state(static fn (Model $record): ?string => static::address($record)?->line1),
            ExportColumn::make('city')
                ->state(static fn (Model $record): ?string => static::address($record)?->city),
            ExportColumn::make('state')
                ->state(static fn (Model $record): ?string => static::address($record)?->state),
            ExportColumn::make('country_code')
                ->label('Country')
                ->state(static fn (Model $record): ?string => static::address($record)?->countryCode),
            ExportColumn::make('status'),
            ExportColumn::make('phone')
                ->state(static fn (Model $record): ?string => static::contactValue($record, 'phone')),
            ExportColumn::make('email')
                ->state(static fn (Model $record): ?string => static::contactValue($record, 'email')),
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

    public static function contactValue(Model $venue, string $type): ?string
    {
        if (! $venue->relationLoaded('contactMethods')) {
            $fallback = match ($type) {
                'phone' => $venue->getAttribute('phone'),
                'email' => $venue->getAttribute('email'),
                default => null,
            };

            return is_string($fallback) ? $fallback : null;
        }

        $contacts = $venue->getRelation('contactMethods');

        if (! $contacts instanceof Collection) {
            return null;
        }

        $now = CarbonImmutable::now();
        $contact = $contacts->first(static function ($contact) use ($type, $now): bool {
            if (! $contact instanceof Model) {
                return false;
            }

            $validFrom = $contact->getAttribute('valid_from');
            $validUntil = $contact->getAttribute('valid_until');

            return $contact->getAttribute('type') === $type
                && (bool) $contact->getAttribute('is_primary')
                && $contact->getAttribute('normalized_value') !== null
                && ($validFrom === null || ($validFrom instanceof DateTimeInterface && CarbonImmutable::createFromInterface($validFrom)->lessThanOrEqualTo($now)))
                && ($validUntil === null || ($validUntil instanceof DateTimeInterface && CarbonImmutable::createFromInterface($validUntil)->greaterThanOrEqualTo($now)));
        });

        if (! $contact instanceof Model) {
            return null;
        }

        $normalizedValue = $contact->getAttribute('normalized_value');
        $rawValue = $normalizedValue ?? $contact->getAttribute('value');
        $value = is_string($rawValue) ? mb_trim($rawValue) : '';

        return $value === '' ? null : $value;
    }

    private static function address(Model $record): ?VenueAddressData
    {
        return app(VenuesApi::class)->venuePrimaryAddress((string) $record->getKey());
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Models;

use AIArmada\Addressing\Database\Factories\AddressCountryFactory;
use AIArmada\Addressing\Features\Geography\Api\GeographyReferenceMaintenance;
use AIArmada\Addressing\Persistence\GeographyDeletionModel;
use AIArmada\CommerceSupport\Features\ReferenceData\Api\ReferenceDataApi;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $iso2
 * @property string $name
 * @property string|null $phone_code
 * @property string|null $iso3
 * @property string|null $numeric_code
 * @property string|null $native
 * @property string|null $capital
 * @property string|null $region
 * @property string|null $subregion
 * @property string|null $tld
 * @property float|null $latitude
 * @property float|null $longitude
 * @property string|null $emoji
 * @property string|null $emojiU
 * @property array<string, string|null>|null $translations
 */
class AddressCountry extends GeographyDeletionModel
{
    use HasFactory;
    use HasUuids;

    protected function performDeleteOnModel(): void
    {
        app(GeographyReferenceMaintenance::class)->clearCountry($this->referenceDeletionKey(AddressCountry::class));

        parent::performDeleteOnModel();
    }

    protected $table = 'countries';

    protected $fillable = [
        'iso2',
        'name',
        'phone_code',
        'iso3',
        'numeric_code',
        'native',
        'capital',
        'region',
        'subregion',
        'tld',
        'latitude',
        'longitude',
        'emoji',
        'emojiU',
        'translations',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'translations' => 'array',
        ];
    }

    /**
     * @return BelongsToMany<Model, $this>
     */
    public function currencies(): BelongsToMany
    {
        return $this->belongsToMany(ModelClassGuard::assertModelClass(app(ReferenceDataApi::class)->currencyModelClass()), 'country_currency_links', 'country_id', 'currency_id');
    }

    /**
     * @return BelongsToMany<Model, $this>
     */
    public function timezones(): BelongsToMany
    {
        return $this->belongsToMany(ModelClassGuard::assertModelClass(app(ReferenceDataApi::class)->timezoneModelClass()), 'country_timezone_links', 'country_id', 'timezone_id');
    }

    /**
     * @return HasMany<State, $this>
     */
    public function states(): HasMany
    {
        return $this->hasMany(State::class, 'country_id');
    }

    protected static function newFactory(): AddressCountryFactory
    {
        return AddressCountryFactory::new();
    }
}

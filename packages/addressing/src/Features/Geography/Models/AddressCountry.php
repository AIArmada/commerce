<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Models;

use AIArmada\Addressing\Database\Factories\AddressCountryFactory;
use AIArmada\Addressing\Features\Geography\Actions\RemoveGeographyRecordAction;
use AIArmada\Addressing\Features\Geography\Api\GeographyReferenceMaintenance;
use AIArmada\Addressing\Persistence\GeographyBuilder;
use AIArmada\CommerceSupport\Features\ReferenceData\Api\ReferenceDataApi;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use RuntimeException;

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
final class AddressCountry extends Model
{
    use HasFactory;
    use HasUuids;

    protected function performDeleteOnModel(): void
    {
        $key = $this->referenceDeletionKey();

        app(GeographyReferenceMaintenance::class)->clearCountry($key);

        app(RemoveGeographyRecordAction::class)->country($key);

        $this->exists = false;
    }

    public function delete(): ?bool
    {
        $rejected = new RuntimeException('Model deletion was rejected.');

        try {
            return $this->getConnection()->transaction(function () use ($rejected): ?bool {
                $deleted = parent::delete();

                if ($deleted === false) {
                    throw $rejected;
                }

                return $deleted;
            });
        } catch (RuntimeException $exception) {
            if ($exception === $rejected) {
                return false;
            }

            throw $exception;
        }
    }

    protected static string $builder = GeographyBuilder::class;

    private function referenceDeletionKey(): string
    {
        $key = $this->getKey();

        if (! is_string($key) || $key !== $this->getRawOriginal($this->getKeyName())) {
            throw new LogicException('Invalid geography deletion identity.');
        }

        $canonical = new self;

        if ($this->getConnection() !== $canonical->getConnection() || $this->getTable() !== $canonical->getTable()) {
            throw new LogicException('Geography deletion requires the canonical connection and table.');
        }

        return $key;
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

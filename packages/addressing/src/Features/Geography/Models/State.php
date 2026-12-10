<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Models;

use AIArmada\Addressing\Database\Factories\StateFactory;
use AIArmada\Addressing\Features\Geography\Actions\RemoveGeographyRecordAction;
use AIArmada\Addressing\Features\Geography\Api\GeographyReferenceMaintenance;
use AIArmada\Addressing\Persistence\GeographyBuilder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use RuntimeException;

/**
 * @property string $id
 * @property string $country_id
 * @property string $name
 * @property string|null $country_code
 * @property string|null $code
 * @property float|null $latitude
 * @property float|null $longitude
 * @property-read AddressCountry $country
 */
final class State extends Model
{
    use HasFactory;
    use HasUuids;

    protected function performDeleteOnModel(): void
    {
        $key = $this->referenceDeletionKey();

        app(GeographyReferenceMaintenance::class)->clearState($key);

        app(RemoveGeographyRecordAction::class)->state($key);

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

    protected $table = 'states';

    protected $fillable = [
        'country_id',
        'name',
        'country_code',
        'code',
        'latitude',
        'longitude',
    ];

    /**
     * @return BelongsTo<AddressCountry, $this>
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(AddressCountry::class, 'country_id');
    }

    /**
     * @return HasMany<City, $this>
     */
    public function cities(): HasMany
    {
        return $this->hasMany(City::class, 'state_id');
    }

    /**
     * @return HasMany<AddressAreaStateLink, $this>
     */
    public function addressAreaLinks(): HasMany
    {
        return $this->hasMany(AddressAreaStateLink::class, 'state_id');
    }

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    protected static function newFactory(): StateFactory
    {
        return StateFactory::new();
    }
}

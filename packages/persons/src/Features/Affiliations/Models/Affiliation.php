<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Affiliations\Models;

use AIArmada\Persons\Database\Factories\AffiliationFactory;
use AIArmada\Persons\Enums\AffiliationType;
use AIArmada\Persons\Features\Affiliations\Actions\DeleteAffiliationRoles;
use AIArmada\Persons\Support\ModelResolver;
use AIArmada\Persons\Support\PersonsModelReferenceGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use RuntimeException;

/**
 * @property string $id
 * @property string $affiliatable_type
 * @property string $affiliatable_id
 * @property string|null $institution_id
 * @property AffiliationType $affiliation_type
 * @property string|null $position
 * @property CarbonImmutable|null $joined_at
 * @property CarbonImmutable|null $left_at
 * @property bool $is_primary
 * @property-read Model $affiliatable
 * @property-read Collection<int, AffiliationRole> $roles
 */
final class Affiliation extends Model
{
    use HasFactory;
    use HasUuids;

    protected $table = 'affiliations';

    /** @var list<string> */
    protected $fillable = [
        'affiliatable_type',
        'affiliatable_id',
        'institution_id',
        'affiliation_type',
        'position',
        'joined_at',
        'left_at',
        'is_primary',
    ];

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

    protected static function booted(): void
    {
        static::saving(function (Affiliation $affiliation): void {
            $affiliation->guardReferences();
        });

        static::deleting(function (Affiliation $affiliation): void {
            app(DeleteAffiliationRoles::class)->execute((string) $affiliation->getKey());
        });

    }

    private function guardReferences(): void
    {
        app(PersonsModelReferenceGuard::class)->resolve(
            ModelResolver::institutionClass(),
            $this->getAttribute('institution_id'),
            'affiliation institution',
        );
    }

    protected static function newFactory(): AffiliationFactory
    {
        return AffiliationFactory::new();
    }

    protected function casts(): array
    {
        return [
            'affiliation_type' => AffiliationType::class,
            'joined_at' => 'immutable_date',
            'left_at' => 'immutable_date',
            'is_primary' => 'boolean',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function affiliatable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function institution(): BelongsTo
    {
        /** @var BelongsTo<Model, $this> $relation */
        $relation = $this->belongsTo(ModelResolver::requireInstitutionClass(), 'institution_id');

        return $relation;
    }

    /**
     * @return HasMany<AffiliationRole, $this>
     */
    public function roles(): HasMany
    {
        return $this->hasMany(AffiliationRole::class, 'affiliation_id');
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Titles\Models;

use AIArmada\Persons\Database\Factories\TitleFactory;
use AIArmada\Persons\Enums\TitleUsagePosition;
use AIArmada\Persons\Features\Titles\Actions\DeleteTitle;
use AIArmada\Persons\Support\ModelResolver;
use AIArmada\Persons\Support\PersonsModelReferenceGuard;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * @property string $id
 * @property string $category_id
 * @property string $name
 * @property string|null $short_form
 * @property string|null $country_id
 * @property string|null $language_code
 * @property TitleUsagePosition $usage_position
 * @property int $sort_order
 * @property string|null $description
 * @property-read TitleCategory $category
 * @property-read Collection<int, TitleAssignment> $assignments
 */
final class Title extends Model
{
    use HasFactory;
    use HasUuids;

    protected $table = 'titles';

    /** @var list<string> */
    protected $fillable = [
        'category_id',
        'name',
        'short_form',
        'country_id',
        'language_code',
        'usage_position',
        'sort_order',
        'description',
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
        static::saving(function (Title $title): void {
            app(PersonsModelReferenceGuard::class)->resolve(
                ModelResolver::countryClass(),
                $title->getAttribute('country_id'),
                'title country',
            );
        });

        static::deleting(function (Title $title): void {
            app(DeleteTitle::class)->deleteAssignments($title);
        });
    }

    protected static function newFactory(): TitleFactory
    {
        return TitleFactory::new();
    }

    protected function casts(): array
    {
        return [
            'usage_position' => TitleUsagePosition::class,
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<TitleCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(TitleCategory::class, 'category_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function country(): BelongsTo
    {
        /** @var BelongsTo<Model, $this> $relation */
        $relation = $this->belongsTo(ModelResolver::requireCountryClass(), 'country_id');

        return $relation;
    }

    /**
     * @return HasMany<TitleAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(TitleAssignment::class, 'title_id');
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Titles\Models;

use AIArmada\Persons\Database\Factories\TitleCategoryFactory;
use AIArmada\Persons\Features\Titles\Actions\DeleteTitleCategory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * @property string $id
 * @property string $code
 * @property string $name
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Title> $titles
 */
final class TitleCategory extends Model
{
    use HasFactory;
    use HasUuids;

    protected $table = 'title_categories';

    /** @var list<string> */
    protected $fillable = [
        'code',
        'name',
        'sort_order',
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
        static::deleting(function (TitleCategory $category): void {
            app(DeleteTitleCategory::class)->deleteDependents($category);
        });
    }

    protected static function newFactory(): TitleCategoryFactory
    {
        return TitleCategoryFactory::new();
    }

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return HasMany<Title, $this>
     */
    public function titles(): HasMany
    {
        return $this->hasMany(Title::class, 'category_id');
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Products\Concerns;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

trait EnforcesOwnerUniqueIdentity
{
    /**
     * @return list<string>
     */
    abstract protected function uniqueIdentityColumns(): array;

    protected static function bootEnforcesOwnerUniqueIdentity(): void
    {
        static::saving(
            function (self $model): void {
                if (! OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                    return;
                }

                $columns = $model->uniqueIdentityColumns();
                $slug = in_array('slug', $columns, true) ? ($model->getAttributes()['slug'] ?? null) : null;
                $slugMaxLength = (int) config('products.seo.slug_max_length', 100);

                if (is_string($slug) && mb_strlen($slug) > $slugMaxLength) {
                    throw new InvalidArgumentException(sprintf(
                        'The slug may not be longer than %d characters.',
                        $slugMaxLength,
                    ));
                }

                $ownerType = $model->getAttribute('owner_type');
                $ownerId = $model->getAttribute('owner_id');

                if ($ownerType === null || $ownerId === null) {
                    $ownerType = null;
                    $ownerId = null;

                    if (! $model->exists) {
                        $owner = OwnerContext::resolve();
                        $ownerType = $owner?->getMorphClass();
                        $ownerId = $owner?->getKey();
                    }
                }

                foreach ($columns as $column) {
                    $value = $model->getAttribute($column);

                    if ($value === null || $value === '') {
                        continue;
                    }

                    $query = $model->newQueryWithoutScopes()
                        ->where($column, $value);

                    if (method_exists($model, 'modifyUniqueIdentityQuery')) {
                        /** @var Builder<self> $query */
                        $query = $model->modifyUniqueIdentityQuery($query);
                    }

                    if ($ownerType === null || $ownerId === null) {
                        $query->whereNull('owner_type')->whereNull('owner_id');
                    } else {
                        $query->where('owner_type', $ownerType)
                            ->where('owner_id', $ownerId);
                    }

                    if ($model->exists) {
                        $query->where($model->getKeyName(), '!=', $model->getKey());
                    }

                    if ($query->exists()) {
                        // Friendly pre-check only; the partial unique indexes
                        // are the real enforcers under concurrency.
                        throw new InvalidArgumentException(sprintf(
                            'The %s "%s" is already used by another record for this owner.',
                            $column,
                            $value,
                        ));
                    }
                }
            }
        );
    }
}

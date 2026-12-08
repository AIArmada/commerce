<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Persistence;

use Illuminate\Database\Eloquent\Model;

final readonly class CanonicalSlugStorage
{
    public static function write(Model $model, string $target): void
    {
        if ($model->exists) {
            $model->newQuery()->whereKey($model->getKey())->toBase()->update(['slug' => $target]);
            $model->forceFill(['slug' => $target])->syncOriginalAttribute('slug');

            return;
        }

        $model::withoutTimestamps(static fn () => $model->forceFill(['slug' => $target])->saveQuietly());
    }
}

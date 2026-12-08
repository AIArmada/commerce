<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Actions;

use AIArmada\CommerceSupport\Contracts\SlugRedirectRecorder;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class CanonicalSlug
{
    public static function persist(Model $model, string $slug, SlugRedirectRecorder $recorder): bool
    {
        return $model->getConnection()->transaction(function () use ($model, $slug, $recorder): bool {
            $current = $model->exists
                ? $model->newQuery()->whereKey($model->getKey())->lockForUpdate()->firstOrFail()->getAttribute('slug')
                : $model->getAttribute('slug');

            $previous = self::normalize($current);
            $target = self::normalize($slug);

            if ($target === null) {
                throw new InvalidArgumentException('A canonical slug must not be blank.');
            }

            if ($model->exists) {
                $model->forceFill(['slug' => $current])->syncOriginalAttribute('slug');

                if ($previous === $target) {
                    return false;
                }

                $model->newQuery()->whereKey($model->getKey())->toBase()->update(['slug' => $target]);
                $model->forceFill(['slug' => $target])->syncOriginalAttribute('slug');
            } else {
                $model::withoutTimestamps(static fn () => $model->forceFill(['slug' => $target])->saveQuietly());
            }

            return self::syncChanged($model, $previous, $recorder);
        });
    }

    public static function syncChanged(Model $model, mixed $previousSlug, SlugRedirectRecorder $recorder): bool
    {
        $reference = EloquentRecordReference::fromModel($model);
        $current = self::normalize($model->getAttribute('slug'));

        if ($reference === null || $current === null) {
            throw new InvalidArgumentException('A persisted record and canonical slug are required.');
        }

        return $recorder->record($reference, self::normalize($previousSlug), $current);
    }

    private static function normalize(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = mb_trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}

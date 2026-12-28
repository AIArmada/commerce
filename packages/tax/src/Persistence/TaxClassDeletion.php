<?php

declare(strict_types=1);

namespace AIArmada\Tax\Persistence;

use AIArmada\Tax\Actions\ReassignDeletedTaxClassRatesAction;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\Queries\TaxReferenceLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use RuntimeException;
use WeakMap;

final class TaxClassDeletion
{
    /** @var WeakMap<TaxClass, true>|null */
    private static ?WeakMap $prepared = null;

    /**
     * @param  list<int|string>  $ids
     */
    public static function execute(array $ids): void
    {
        $normalized = [];

        foreach ($ids as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new AuthorizationException('Tax record is not accessible in the current owner scope.');
            }

            $id = mb_strtolower($id);
            $normalized[$id] = $id;
        }

        $ids = array_values($normalized);

        if ($ids === []) {
            return;
        }

        $connection = (new TaxClass)->getConnection();

        $connection->transaction(function () use ($ids, $connection): void {
            $owner = TaxOwnerScope::resolve([]);

            $locked = TaxReferenceLock::lockClassesForDeletion(
                $owner?->getMorphClass(),
                $owner === null ? null : (string) $owner->getKey(),
                $connection->getName(),
            );

            $targets = [];

            foreach ($ids as $id) {
                $target = $locked->first(
                    static fn (TaxClass $class): bool => (string) $class->getKey() === $id,
                );

                if (! $target instanceof TaxClass) {
                    throw new AuthorizationException('Tax record is not accessible in the current owner scope.');
                }

                $targets[] = $target;
            }

            app(ReassignDeletedTaxClassRatesAction::class)->executeMany($targets, $locked);

            foreach ($targets as $target) {
                self::markPrepared($target);

                try {
                    if ($target->delete() !== true) {
                        throw new RuntimeException('Tax class deletion was cancelled.');
                    }
                } finally {
                    self::forgetPrepared($target);
                }
            }
        });
    }

    public static function isPrepared(TaxClass $class): bool
    {
        return self::$prepared !== null && isset(self::$prepared[$class]);
    }

    private static function markPrepared(TaxClass $class): void
    {
        self::$prepared ??= new WeakMap;
        self::$prepared[$class] = true;
    }

    private static function forgetPrepared(TaxClass $class): void
    {
        if (self::$prepared !== null) {
            unset(self::$prepared[$class]);
        }
    }
}

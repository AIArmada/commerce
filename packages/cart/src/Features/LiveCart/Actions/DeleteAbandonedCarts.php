<?php

declare(strict_types=1);

namespace AIArmada\Cart\Features\LiveCart\Actions;

use AIArmada\Cart\Features\LiveCart\Api\AbandonedCartCleanup;
use AIArmada\Cart\Features\LiveCart\Models\CartModel;
use AIArmada\Cart\Features\LiveCart\Persistence\CartOwnerScope;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class DeleteAbandonedCarts implements AbandonedCartCleanup
{
    public function owners(): array
    {
        if (! CartModel::ownerScopingEnabled()) {
            return [];
        }

        if (! OwnerContext::isExplicitGlobal()) {
            throw new AuthorizationException('Cart owner enumeration requires explicit global owner context.');
        }

        $columns = OwnerTupleColumns::forModelClass(CartModel::class);

        $owners = [];

        foreach (DB::table('carts')->select([$columns->ownerTypeColumn, $columns->ownerIdColumn])->distinct()->get() as $row) {
            $type = $row->{$columns->ownerTypeColumn};
            $id = $row->{$columns->ownerIdColumn};

            if (($type !== null && ! is_string($type)) || ($id !== null && ! is_string($id) && ! is_int($id))) {
                throw new InvalidArgumentException('Invalid stored cart owner tuple.');
            }

            $owners[] = [$columns->ownerTypeColumn => $type, $columns->ownerIdColumn => $id];
        }

        return $owners;
    }

    public function count(
        bool $useExpired,
        int $days,
        CarbonInterface $now,
        ?string $ownerType,
        string | int | null $ownerId,
        bool $deleteMode,
    ): int {
        return $this->query($useExpired, $days, $now, $ownerType, $ownerId, $deleteMode)->count();
    }

    public function execute(
        bool $useExpired,
        int $days,
        CarbonInterface $now,
        int $batchSize,
        ?string $ownerType,
        string | int | null $ownerId,
        bool $deleteMode,
    ): int {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Cart cleanup batch size must be positive.');
        }

        $processed = 0;
        $lastId = null;

        while (true) {
            $query = $this->query($useExpired, $days, $now, $ownerType, $ownerId, $deleteMode);

            if ($lastId !== null) {
                $query->where('id', '>', $lastId);
            }

            $ids = $query->orderBy('id')->limit($batchSize)->pluck('id');

            if ($ids->isEmpty()) {
                return $processed;
            }

            $lastId = (string) $ids->last();

            $conditions = static function (Builder $query) use ($useExpired, $days, $now, $deleteMode): void {
                if ($deleteMode) {
                    $query->whereNotNull('abandoned_at');

                    return;
                }

                if ($useExpired) {
                    $query->whereNull('expired_at')
                        ->whereNotNull('expires_at')
                        ->where('expires_at', '<', $now);

                    return;
                }

                $query->whereNull('abandoned_at')
                    ->where('updated_at', '<', $now->copy()->subDays($days));
            };

            if (CartModel::ownerScopingEnabled()) {
                $columns = OwnerTupleColumns::forModelClass(CartModel::class);

                $deleted = DB::table('carts')
                    ->where($columns->ownerTypeColumn, $ownerType)
                    ->where($columns->ownerIdColumn, $ownerId)
                    ->where($conditions)
                    ->whereIn('id', $ids->all())
                    ->delete();
            } else {
                $deleted = DB::table('carts')
                    ->where($conditions)
                    ->whereIn('id', $ids->all())
                    ->delete();
            }

            $processed += $deleted;
        }
    }

    private function query(
        bool $useExpired,
        int $days,
        CarbonInterface $now,
        ?string $ownerType,
        string | int | null $ownerId,
        bool $deleteMode,
    ): Builder {
        if ($days < 0) {
            throw new InvalidArgumentException('Cart cleanup age must not be negative.');
        }

        $query = DB::table('carts');

        if (CartModel::ownerScopingEnabled()) {
            $this->assertOwnerScopeMatches($ownerType, $ownerId);
            CartOwnerScope::applyForOwner($query, $ownerType, $ownerId);
        }

        if ($deleteMode) {
            return $query->whereNotNull('abandoned_at');
        }

        if ($useExpired) {
            return $query->whereNull('expired_at')
                ->whereNotNull('expires_at')
                ->where('expires_at', '<', $now);
        }

        return $query->whereNull('abandoned_at')
            ->where('updated_at', '<', $now->copy()->subDays($days));
    }

    private function assertOwnerScopeMatches(?string $ownerType, string | int | null $ownerId): void
    {
        if ($ownerType === null && $ownerId === null) {
            if (! OwnerContext::isExplicitGlobal()) {
                throw new AuthorizationException('Global cart cleanup requires explicit global owner context.');
            }

            return;
        }

        $ambient = OwnerContext::resolve();

        if ($ambient === null
            || $ambient->getMorphClass() !== $ownerType
            || (string) $ambient->getKey() !== (string) $ownerId
        ) {
            throw new AuthorizationException('Cart cleanup must run inside the owner scope being cleaned.');
        }
    }
}

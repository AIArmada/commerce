<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Persistence;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Promotions\Models\Promotion;
use Illuminate\Auth\Access\AuthorizationException;

trait DeletesPromotionAtomically
{
    public function delete(): ?bool
    {
        if (! $this->exists) {
            return null;
        }

        $connection = $this->getConnection();
        $promotionId = $this->getKey();

        if (! is_string($promotionId) || $promotionId !== $this->getRawOriginal($this->getKeyName())) {
            throw new AuthorizationException('Invalid promotion deletion identity.');
        }

        $ownerScoped = OwnerScopeConfigFactory::fromConfig('promotions.owner')->enabled;

        if ($ownerScoped && $connection !== (new Promotion)->getConnection()) {
            throw new AuthorizationException('Promotion connection differs from the owner write connection.');
        }

        return $connection->transaction(function () use ($connection, $promotionId, $ownerScoped): ?bool {
            $locked = $ownerScoped
                ? OwnerWriteGuard::findOrFailForOwner(Promotion::class, $promotionId, lockForUpdate: true)
                : Promotion::on($this->getConnectionName())->whereKey($promotionId)->lockForUpdate()->first();

            if (! $locked instanceof Promotion) {
                return false;
            }

            $deleted = parent::delete();

            if ($deleted !== true) {
                return $deleted;
            }

            $connection->table((string) config('promotions.database.tables.promotionables', 'promotionables'))
                ->where('promotion_id', $promotionId)
                ->delete();

            return true;
        });
    }
}

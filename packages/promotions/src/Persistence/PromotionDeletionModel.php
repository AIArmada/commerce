<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Persistence;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Promotions\Models\Promotion;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Throwable;

abstract class PromotionDeletionModel extends Model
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

        $connection->beginTransaction();

        try {
            $locked = $ownerScoped
                ? OwnerWriteGuard::findOrFailForOwner(Promotion::class, $promotionId, lockForUpdate: true)
                : Promotion::on($this->getConnectionName())->whereKey($promotionId)->lockForUpdate()->first();

            if (! $locked instanceof Promotion) {
                $connection->rollBack();

                return false;
            }

            $deleted = parent::delete();

            if ($deleted !== true) {
                $connection->rollBack();

                return $deleted;
            }

            $connection->commit();

            return true;
        } catch (Throwable $exception) {
            $connection->rollBack();
            $this->exists = true;

            throw $exception;
        }
    }

    protected function performDeleteOnModel(): void
    {
        $promotionId = $this->getRawOriginal($this->getKeyName());

        if (! is_string($promotionId) || $promotionId !== $this->getKey()) {
            throw new AuthorizationException('Invalid promotion deletion identity.');
        }

        $this->setKeysForSaveQuery($this->newModelQuery())->toBase()->delete();

        $this->getConnection()
            ->table((string) config('promotions.database.tables.promotionables', 'promotionables'))
            ->where('promotion_id', $promotionId)
            ->delete();

        $this->exists = false;
    }
}

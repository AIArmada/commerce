<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Persistence;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Promotions\Models\Promotion;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphPivot;

final class PromotionTargetPivot extends MorphPivot
{
    protected $table = 'promotionables';

    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(function () use ($options): bool {
            $this->lockPromotion();

            return parent::save($options);
        });
    }

    public function delete(): int
    {
        return $this->getConnection()->transaction(function (): int {
            $this->lockPromotion();

            return parent::delete();
        });
    }

    private function lockPromotion(): void
    {
        $promotionId = $this->getAttribute('promotion_id');
        $parent = $this->pivotParent;
        $related = $this->pivotRelated;

        if (
            ! $parent instanceof Promotion
            || ! $related instanceof Model
            || ! is_string($promotionId)
            || $promotionId !== $parent->getKey()
            || $this->getAttribute('promotionable_type') !== $related->getMorphClass()
            || ($this->exists && $this->isDirty(['promotion_id', 'promotionable_id', 'promotionable_type']))
        ) {
            throw new AuthorizationException('Invalid promotion target identity.');
        }

        $this->setMorphType('promotionable_type');
        $this->setMorphClass($related->getMorphClass());

        if (OwnerScopeConfigFactory::fromConfig('promotions.owner')->enabled) {
            if ((new Promotion)->getConnection() !== $this->getConnection()) {
                throw new AuthorizationException('Promotion target connection differs from the owner write connection.');
            }

            OwnerWriteGuard::findOrFailForOwner(Promotion::class, $promotionId, lockForUpdate: true);

            return;
        }

        Promotion::on($this->getConnectionName())->whereKey($promotionId)->lockForUpdate()->firstOrFail();
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Moderation\Actions;

use AIArmada\Moderation\Enums\BlockStatus;
use AIArmada\Moderation\Models\Block;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

final readonly class ExpireDeletedEntityBlocksAction
{
    public function execute(Model $entity): void
    {
        $block = new Block;

        if ($entity->getConnection() !== $block->getConnection()) {
            throw new LogicException('Expiring blocks requires a shared database connection with the target.');
        }

        Block::on($block->getConnectionName())
            ->withoutOwnerScope()
            ->where('blockable_type', $entity->getMorphClass())
            ->where('blockable_id', $entity->getKey())
            ->where('status', BlockStatus::Active)
            ->update([
                'status' => BlockStatus::Expired->value,
                'updated_at' => CarbonImmutable::now(),
            ]);
    }
}

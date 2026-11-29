<?php

declare(strict_types=1);

namespace AIArmada\Cart\Runtime\Conditions\Pipeline;

use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\Enums\ConditionPhase;
use AIArmada\Cart\Conditions\Enums\ConditionScope;

final readonly class ConditionAdjustment
{
    public function __construct(
        public string $name,
        public string $type,
        public ConditionPhase $phase,
        public ConditionScope $scope,
        public int $delta,
        public bool $shippingBucket = false,
        public ?string $attachedItemId = null,
    ) {}

    public static function fromCondition(CartCondition $condition, int $delta, bool $shippingBucket = false, ?string $attachedItemId = null): self
    {
        $target = $condition->getTargetDefinition();

        return new self($condition->getName(), $condition->getType(), $target->phase, $target->scope, $delta, $shippingBucket, $attachedItemId);
    }

    /** @return array{name: string, type: string, phase: string, scope: string, delta: int, shipping_bucket: bool, attached_item_id: ?string} */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type,
            'phase' => $this->phase->value,
            'scope' => $this->scope->value,
            'delta' => $this->delta,
            'shipping_bucket' => $this->shippingBucket,
            'attached_item_id' => $this->attachedItemId,
        ];
    }
}

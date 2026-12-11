<?php

declare(strict_types=1);

use AIArmada\Cart\Features\Snapshots\Models\CartSnapshotCondition;
use AIArmada\Cart\Features\Snapshots\Models\CartSnapshotItem;

it('treats non-array nullable snapshot JSON as empty', function (): void {
    $item = new CartSnapshotItem;
    $item->setRawAttributes([
        'conditions' => json_encode('not-an-array', JSON_THROW_ON_ERROR),
        'attributes' => json_encode('not-an-array', JSON_THROW_ON_ERROR),
    ]);

    expect($item->hasConditions())->toBeFalse()
        ->and($item->getConditionsCountAttribute())->toBe(0)
        ->and($item->getAttributesCountAttribute())->toBe(0);

    $condition = new CartSnapshotCondition;
    $condition->setRawAttributes([
        'attributes' => json_encode('not-an-array', JSON_THROW_ON_ERROR),
    ]);

    expect($condition->getAttributesCountAttribute())->toBe(0);
});

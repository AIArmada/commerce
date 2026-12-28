<?php

declare(strict_types=1);

namespace AIArmada\Events\Platform;

use AIArmada\Events\Contracts\ResolvesEventTimeExpression;
use AIArmada\Events\Data\EventTimeExpressionData;
use DateTimeInterface;

final class DefaultEventTimeExpressionResolver implements ResolvesEventTimeExpression
{
    public function resolve(EventTimeExpressionData $expression, array $context = []): ?DateTimeInterface
    {
        return $expression->resolvedStartsAt;
    }
}

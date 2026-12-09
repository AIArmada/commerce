<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Support;

use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;

final class NullOwnerResolver implements OwnerResolverInterface
{
    public function resolve(): ?RecordReference
    {
        return null;
    }
}

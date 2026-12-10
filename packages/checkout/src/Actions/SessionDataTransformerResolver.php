<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Actions;

use AIArmada\Checkout\Runtime\SessionDataTransformerInterface;
use AIArmada\Checkout\Transformers\NullSessionDataTransformer;
use RuntimeException;

final readonly class SessionDataTransformerResolver
{
    public function resolve(string $type): SessionDataTransformerInterface
    {
        $transformerClass = config("checkout.transformers.{$type}", NullSessionDataTransformer::class);

        $transformer = is_string($transformerClass) && class_exists($transformerClass)
            ? new $transformerClass
            : null;

        if (! $transformer instanceof SessionDataTransformerInterface) {
            throw new RuntimeException("Checkout {$type} transformer must implement " . SessionDataTransformerInterface::class);
        }

        return $transformer;
    }
}

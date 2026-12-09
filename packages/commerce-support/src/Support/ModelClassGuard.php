<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Support;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class ModelClassGuard
{
    /**
     * @return class-string<Model>
     */
    public static function assertModelClass(string $class): string
    {
        if (! is_a($class, Model::class, true)) {
            throw new LogicException(sprintf('Api model class [%s] must be an Eloquent model class-string.', $class));
        }

        return $class;
    }
}

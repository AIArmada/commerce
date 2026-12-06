<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Persistence;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
final class GeographyBuilder extends Builder
{
    public function delete(): never
    {
        throw new LogicException('Delete geography through individual model deletion.');
    }

    public function forceDelete(): never
    {
        throw new LogicException('Delete geography through individual model deletion.');
    }

    public function truncate(): never
    {
        throw new LogicException('Geography truncation bypasses dependent record protection.');
    }
}

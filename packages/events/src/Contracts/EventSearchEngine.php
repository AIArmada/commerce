<?php

declare(strict_types=1);

namespace AIArmada\Events\Contracts;

/** @template-covariant TResult of object = object */
interface EventSearchEngine
{
    /**
     * @param  array<string, mixed>  $criteria
     * @return iterable<TResult>
     */
    public function search(array $criteria): iterable;
}

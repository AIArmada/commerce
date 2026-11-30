<?php

declare(strict_types=1);

namespace AIArmada\Events\Contracts;

interface EventSearchEngine
{
    /**
     * @param  array<string, mixed>  $criteria
     * @return iterable<\Illuminate\Database\Eloquent\Model>
     */
    public function search(array $criteria): iterable;
}

<?php

declare(strict_types=1);

namespace AIArmada\Events\Contracts;

use Illuminate\Database\Eloquent\Model;

interface EventSearchEngine
{
    /**
     * @param  array<string, mixed>  $criteria
     * @return iterable<Model>
     */
    public function search(array $criteria): iterable;
}

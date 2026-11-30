<?php

declare(strict_types=1);

namespace AIArmada\Events\Contracts;

interface EventSearchPayloadResolver
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function resolve(array $payload): array;
}

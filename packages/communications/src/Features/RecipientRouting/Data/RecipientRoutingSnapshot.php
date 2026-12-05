<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Data;

final readonly class RecipientRoutingSnapshot
{
    /**
     * @param  array<string, mixed>|null  $basePreference
     * @param  list<array<string, mixed>>  $destinations
     */
    public function __construct(public ?array $basePreference, public array $destinations) {}
}

<?php

declare(strict_types=1);

it('seeds provider shard 15 of 16 with consistent states, areas, links, and metadata', function (): void {
    $failures = [];

    foreach ($this->geographySeedShard(14, 16) as $providerClass) {
        array_push($failures, ...$this->seedProviderConsistently($providerClass));
    }

    expect($failures)->toBe([]);
});

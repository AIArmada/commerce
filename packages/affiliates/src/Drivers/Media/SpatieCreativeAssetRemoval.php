<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Drivers\Media;

use AIArmada\Affiliates\Contracts\CreativeAssetRemoval;
use AIArmada\Affiliates\Features\Programs\Actions\RemoveCreativeMedia;

final readonly class SpatieCreativeAssetRemoval implements CreativeAssetRemoval
{
    public function __construct(private RemoveCreativeMedia $removal) {}

    public function remove(string $creativeId, string $morphType, int $connectionIdentity, ?string $collection): void
    {
        $this->removal->remove($creativeId, $morphType, $connectionIdentity, $collection);
    }
}

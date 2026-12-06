<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Data;

final readonly class ActorInteractionSelection
{
    /**
     * @param  list<string>  $followableTypes
     * @param  list<string>  $bookmarkableTypes
     * @param  list<string>  $respondableTypes
     * @param  list<string>  $responseTypes
     */
    public function __construct(
        public array $followableTypes,
        public array $bookmarkableTypes,
        public array $respondableTypes,
        public array $responseTypes = [],
    ) {}
}

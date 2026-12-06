<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Data;

use Illuminate\Database\Eloquent\Model;

/** @template TModel of Model */
final readonly class CreatedInteractionData
{
    /** @param TModel $record */
    public function __construct(
        public Model $record,
        public bool $created,
    ) {}
}

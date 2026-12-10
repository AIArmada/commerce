<?php

declare(strict_types=1);

namespace AIArmada\Growth\EntryPoints\Http;

use Illuminate\Database\Eloquent\Model;

final readonly class RequestExperimentSubjects
{
    public function __construct(
        public ?Model $identity,
        public ?Model $session,
        public ?string $anonymousId,
    ) {}
}

<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Events;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final readonly class BookmarkCreated
{
    public string $occurrenceId;

    public function __construct(
        public string $bookmarkId,
        public string $actorType,
        public string $actorId,
        public string $subjectType,
        public string $subjectId,
        public ?string $ownerType,
        public ?string $ownerId,
        public CarbonImmutable $occurredAt,
    ) {
        $this->occurrenceId = (string) Str::uuid7();
    }
}

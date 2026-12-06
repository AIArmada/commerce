<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Api;

use Illuminate\Support\Str;

final readonly class AffiliateHistoryRow
{
    /** @param array<string, mixed> $attributes */
    public function __construct(public AffiliateLifecycleReference $affiliate, public array $attributes) {}

    public function id(): ?string
    {
        $id = $this->attributes['id'] ?? null;

        return is_string($id) && Str::isUuid($id) ? $id : null;
    }

    public function matchesOwner(): bool
    {
        return ($this->attributes['owner_type'] ?? null) === $this->affiliate->ownerType
            && ($this->attributes['owner_id'] ?? null) === $this->affiliate->ownerId;
    }

    public function matchesAffiliate(): bool
    {
        return ($this->attributes['affiliate_id'] ?? null) === $this->affiliate->id;
    }
}

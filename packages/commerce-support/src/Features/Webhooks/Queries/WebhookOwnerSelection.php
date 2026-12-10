<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Queries;

use AIArmada\CommerceSupport\Features\Webhooks\Models\WebhookRecord;
use Illuminate\Database\Eloquent\Builder;

final readonly class WebhookOwnerSelection
{
    public function __construct(
        public bool $unfiltered,
        public ?string $ownerType,
        public ?string $ownerId,
        public bool $includeGlobal,
    ) {}

    public static function unfiltered(): self
    {
        return new self(true, null, null, false);
    }

    /**
     * @param  Builder<WebhookRecord>  $query
     * @return Builder<WebhookRecord>
     */
    public function applyTo(Builder $query): Builder
    {
        if ($this->unfiltered) {
            return $query;
        }

        if ($this->ownerType === null) {
            return $query->whereNull('owner_type')->whereNull('owner_id');
        }

        return $query->where(function (Builder $inner): void {
            $inner->where('owner_type', $this->ownerType)->where('owner_id', $this->ownerId);

            if ($this->includeGlobal) {
                $inner->orWhere(function (Builder $global): void {
                    $global->whereNull('owner_type')->whereNull('owner_id');
                });
            }
        });
    }
}

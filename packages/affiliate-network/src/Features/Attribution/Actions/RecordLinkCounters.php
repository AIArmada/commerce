<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Actions;

use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use Illuminate\Support\Facades\DB;

final class RecordLinkCounters
{
    public function execute(string $linkId, int $revenueDeltaMinor, int $conversionDelta = 1): void
    {
        DB::transaction(function () use ($linkId, $revenueDeltaMinor, $conversionDelta): void {
            $link = AffiliateOfferLink::query()
                ->withoutGlobalScopes()
                ->whereKey($linkId)
                ->lockForUpdate()
                ->first();

            if (! $link instanceof AffiliateOfferLink) {
                return;
            }

            $link->forceFill([
                'conversions' => max(0, (int) $link->conversions + $conversionDelta),
                'revenue' => max(0, (int) $link->revenue + $revenueDeltaMinor),
            ])->save();
        });
    }
}

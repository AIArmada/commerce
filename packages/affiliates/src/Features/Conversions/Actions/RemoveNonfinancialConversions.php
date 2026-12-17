<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class RemoveNonfinancialConversions
{
    public function __construct(private AffiliateProfileReader $profiles) {}

    public function handle(AffiliateLifecycleReference $reference): void
    {
        $connection = (new AffiliateConversion)->getConnection();

        $connection->transaction(function () use ($reference, $connection): void {
            $profile = $this->profiles->lock($reference->id, spl_object_id($connection));

            if ($profile === null || ! $reference->matches($profile->reference)) {
                throw new AuthorizationException('Affiliate reference is outside the authorized identity.');
            }

            AffiliateConversion::query()
                ->where('affiliate_id', $reference->id)
                ->where('owner_type', $reference->ownerType)
                ->where('owner_id', $reference->ownerId)
                ->whereNull('affiliate_payout_id')
                ->whereNull('released_payout_ids')
                ->whereNull('posting_event_key')
                ->whereNull('paid_at')
                ->where('commission_minor', 0)
                ->where('held_minor', 0)
                ->where('value_minor', 0)
                ->where('subtotal_minor', 0)
                ->where('status', '!=', PaidConversion::$name)
                ->delete();
        });
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts\Queries;

use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final class AuthorizedPayoutSelection
{
    /**
     * @param  Collection<int, Model>  $records
     * @return list<AffiliatePayout>
     */
    public function resolve(Collection $records): array
    {
        $ids = [];

        foreach ($records as $record) {
            if (! $record instanceof AffiliatePayout || ! $record->exists || $record->getKey() === null) {
                throw new AuthorizationException('Invalid payout selection.');
            }

            $ids[] = (string) $record->getKey();
        }

        $payouts = [];

        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $query = OwnerUiScope::apply(AffiliatePayout::query(), includeGlobal: false);
            $found = $query->whereKey($chunk)->get()->keyBy(fn (AffiliatePayout $payout): string => (string) $payout->getKey());

            foreach ($chunk as $id) {
                $payout = $found->get($id);

                if ($payout === null) {
                    throw new AuthorizationException('Referenced record is not accessible in the current owner scope.');
                }

                Gate::authorize('update', $payout);

                $payouts[] = $payout;
            }
        }

        return $payouts;
    }
}

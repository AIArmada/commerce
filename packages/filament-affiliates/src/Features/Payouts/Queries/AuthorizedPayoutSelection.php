<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts\Queries;

use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final class AuthorizedPayoutSelection
{
    /**
     * @param  Collection<int, Model>  $records
     * @return list<Model>
     */
    public function resolve(Collection $records): array
    {
        $ids = [];

        foreach ($records as $record) {
            if (! $record->exists || $record->getKey() === null) {
                throw new AuthorizationException('Invalid payout selection.');
            }

            $ids[] = (string) $record->getKey();
        }

        $payouts = [];

        /** @var class-string<Model> $payoutClass */
        $payoutClass = app(PayoutAdministration::class)->payoutModelClass();

        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $query = OwnerUiScope::apply($payoutClass::query(), includeGlobal: false);
            $found = $query->whereKey($chunk)->get()->keyBy(fn (Model $payout): string => (string) $payout->getKey());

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

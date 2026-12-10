<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Queries;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionHistoryReader;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

final readonly class ReadConversionHistory implements ConversionHistoryReader
{
    public function hasSubjectReference(string $identifier, ?string $instance): bool
    {
        return AffiliateConversion::query()->forOwner(includeGlobal: false)
            ->where('subject_key', $identifier)
            ->when($instance !== null, fn ($query) => $query->where('subject_instance', $instance))
            ->exists();
    }

    /** @return Builder<AffiliateConversion> */
    public function globalAffiliateHistoryQuery(int $connectionIdentity): Builder
    {
        if (! OwnerContext::isExplicitGlobal()) {
            throw new AuthorizationException('Cross-owner conversion history discovery requires explicit global context.');
        }

        $model = new AffiliateConversion;

        if (spl_object_id($model->getConnection()) !== $connectionIdentity) {
            throw new LogicException('Conversion history protection requires a shared database connection.');
        }

        return AffiliateConversion::query()->withoutOwnerScope()->select($model->qualifyColumn('affiliate_id'));
    }

    public function hasAffiliateHistory(string $affiliateId, int $connectionIdentity): bool
    {
        if (spl_object_id((new AffiliateConversion)->getConnection()) !== $connectionIdentity) {
            throw new LogicException('Conversion history protection requires a shared database connection.');
        }

        return AffiliateConversion::query()->withoutOwnerScope()->where('affiliate_id', $affiliateId)->exists();
    }
}

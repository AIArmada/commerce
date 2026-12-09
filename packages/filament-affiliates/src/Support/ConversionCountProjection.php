<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Support;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAdministration;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

final class ConversionCountProjection
{
    /** @return Builder<Model> */
    public static function query(): Builder
    {
        /** @var class-string<Model> $affiliateClass */
        $affiliateClass = app(AffiliateAdministration::class)->affiliateModelClass();

        /** @var class-string<Model> $conversionClass */
        $conversionClass = app(ConversionAdministration::class)->conversionModelClass();
        $affiliate = new $affiliateClass;
        $conversion = new $conversionClass;

        if ($affiliate->getConnection() !== $conversion->getConnection()) {
            throw new LogicException('Conversion count projection requires a shared database connection.');
        }

        return OwnerUiScope::apply($conversionClass::query(), includeGlobal: true)
            ->selectRaw('COUNT(*)')
            ->whereNull($conversion->qualifyColumn('parent_conversion_id'))
            ->whereColumn($conversion->qualifyColumn('affiliate_id'), $affiliate->qualifyColumn('id'));
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources\AffiliatePayoutResource\Pages;

use AIArmada\Affiliates\Features\Conversions\Api\PayoutConversionSelection;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAdministration;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateReferenceReader;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources\AffiliatePayoutResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class CreateAffiliatePayout extends CreateRecord
{
    protected static string $resource = AffiliatePayoutResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $affiliate = $this->resolveAffiliate($data['affiliate_id'] ?? null);
        $conversionIds = $this->resolveConversionIds($data['conversion_ids'] ?? null);
        $this->assertConversionsBelongToAffiliate($conversionIds, $affiliate);

        $attributes = [];
        $notes = isset($data['notes']) && is_string($data['notes']) ? mb_trim($data['notes']) : '';
        $overrideReason = isset($data['payout_override_reason']) && is_string($data['payout_override_reason'])
            ? mb_trim($data['payout_override_reason'])
            : '';

        if ($notes !== '') {
            $attributes['metadata'] = ['notes' => $notes];
        }

        if (isset($data['scheduled_at'])) {
            $attributes['scheduled_at'] = $data['scheduled_at'];
        }

        if ($overrideReason !== '') {
            $attributes['payout_override_reason'] = $overrideReason;
        }

        try {
            $payoutId = app(PayoutAdministration::class)->create((string) $affiliate->getKey(), $conversionIds, $attributes);

            $model = static::getResource()::getModel();

            return $model::query()->findOrFail($payoutId);
        } catch (InvalidArgumentException | ModelNotFoundException $exception) {
            $field = str_contains($exception->getMessage(), 'cannot receive payouts')
                ? 'payout_override_reason'
                : 'conversion_ids';

            throw ValidationException::withMessages([
                'data.' . $field => $exception->getMessage(),
            ]);
        }
    }

    private function resolveAffiliate(mixed $affiliateId): Model
    {
        if (! is_string($affiliateId) && ! is_int($affiliateId)) {
            throw ValidationException::withMessages([
                'data.affiliate_id' => 'The selected affiliate is invalid.',
            ]);
        }

        /** @var class-string<Model> $affiliateClass */
        $affiliateClass = app(AffiliateAdministration::class)->affiliateModelClass();

        try {
            $affiliate = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
                ? OwnerWriteGuard::findOrFailForOwner(
                    $affiliateClass,
                    (string) $affiliateId,
                    includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal,
                    message: 'The selected affiliate is not accessible in the current owner scope.',
                )
                : $affiliateClass::query()->find((string) $affiliateId);
        } catch (AuthorizationException | InvalidArgumentException) {
            throw ValidationException::withMessages([
                'data.affiliate_id' => 'The selected affiliate is not accessible in the current owner scope.',
            ]);
        }

        if (! $affiliate instanceof Model) {
            throw ValidationException::withMessages([
                'data.affiliate_id' => 'The selected affiliate is invalid.',
            ]);
        }

        $profile = app(AffiliateProfileReader::class)->find(
            (string) $affiliate->getKey(),
            spl_object_id($affiliate->getConnection()),
            includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal,
        );

        if ($profile === null || ! $profile->commercial) {
            throw ValidationException::withMessages([
                'data.affiliate_id' => 'Only commercial-purpose affiliates can receive payouts.',
            ]);
        }

        return $affiliate;
    }

    /**
     * @return array<int, string>
     */
    private function resolveConversionIds(mixed $selectedIds): array
    {
        if (! is_array($selectedIds) || $selectedIds === []) {
            throw ValidationException::withMessages([
                'data.conversion_ids' => 'Select at least one approved conversion for this payout.',
            ]);
        }

        $conversionIds = [];

        foreach ($selectedIds as $selectedId) {
            if ((! is_string($selectedId) && ! is_int($selectedId)) || (string) $selectedId === '') {
                throw ValidationException::withMessages([
                    'data.conversion_ids' => 'One or more selected conversions are invalid.',
                ]);
            }

            $conversionIds[] = (string) $selectedId;
        }

        return array_values(array_unique($conversionIds));
    }

    /**
     * @param  array<int, string>  $conversionIds
     */
    private function assertConversionsBelongToAffiliate(array $conversionIds, Model $affiliate): void
    {
        try {
            app(PayoutConversionSelection::class)->assertManualSelection(array_values($conversionIds), (string) $affiliate->getKey());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'data.conversion_ids' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<int, string>|null  $selectedIds
     * @return array<string, string>
     */
    public static function conversionOptions(mixed $affiliateId, ?string $search, ?array $selectedIds = null): array
    {
        if ((! is_string($affiliateId) && ! is_int($affiliateId)) || (string) $affiliateId === '') {
            return [];
        }

        return app(PayoutConversionSelection::class)->manualOptions(
            (string) $affiliateId,
            $search,
            $selectedIds === null ? null : array_values(array_map(static fn ($selectedId): string => (string) $selectedId, $selectedIds)),
        );
    }

    /** @return array<string, string> */
    public static function affiliateOptions(string $search): array
    {
        return app(AffiliateReferenceReader::class)->commercialOptions($search);
    }
}

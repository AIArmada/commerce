<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Data\AffiliateConversionData;
use AIArmada\Affiliates\Events\AffiliateConversionRecorded;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionPricing;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Webhooks\Api\WebhookApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use LogicException;

final readonly class AllocateUplineCommissions
{
    public function __construct(
        private Dispatcher $events,
        private WebhookApi $webhooks,
        private ApplyConversionAccounting $accounting,
    ) {}

    /** @param array<AffiliateConversionData> $baseConversions */
    public function handle(array $baseConversions, bool $autoApprove, ConversionStatus $statusEnum, ?string $attributionId): void
    {
        $config = config('affiliates.payouts.multi_level', []);

        if (! ($config['enabled'] ?? false)) {
            return;
        }

        $levels = $config['levels'] ?? [];

        if ($levels === [] || ! is_array($levels)) {
            return;
        }

        $connection = (new AffiliateConversion)->getConnection();
        $connectionIdentity = spl_object_id($connection);
        app(AffiliateAccessGuard::class)->assertConnection($connectionIdentity);
        $profiles = app(AffiliateProfileReader::class);

        $connection->transaction(function () use ($baseConversions, $autoApprove, $statusEnum, $attributionId, $levels, $connectionIdentity, $profiles, $connection): void {
            foreach ($baseConversions as $conversionData) {
                $ownerType = $conversionData->ownerType;
                $ownerId = $conversionData->ownerId === null ? null : (string) $conversionData->ownerId;
                $owner = OwnerContext::fromTypeAndId($ownerType, $ownerId);

                OwnerContext::withOwner($owner, function () use ($conversionData, $autoApprove, $statusEnum, $attributionId, $levels, $connectionIdentity, $profiles, $connection, $owner, $ownerType, $ownerId): void {
                    $base = AffiliateConversion::query()->forOwner(includeGlobal: false)->whereKey($conversionData->id)->first();

                    if ($base === null || $base->affiliate_id !== $conversionData->affiliateId
                        || $base->commission_currency !== $conversionData->commissionCurrency
                        || $base->owner_type !== $ownerType || (string) $base->owner_id !== (string) $ownerId) {
                        return;
                    }
                    $affiliate = $profiles->lock($conversionData->affiliateId, $connectionIdentity, includeGlobal: $owner === null);

                    if (! $affiliate || ! $affiliate->commercial) {
                        return;
                    }

                    if ($affiliate->reference->ownerType !== $ownerType
                        || ($affiliate->reference->ownerId === null ? null : (string) $affiliate->reference->ownerId) !== $ownerId) {
                        return;
                    }

                    $overrideLevels = $conversionData->uplineLevels;

                    $resolvedLevels = $levels;

                    if (is_array($overrideLevels)) {
                        usort($overrideLevels, static fn (array $a, array $b): int => ($a['level'] ?? 0) <=> ($b['level'] ?? 0));
                        $resolvedLevels = $overrideLevels;
                    }

                    $current = $affiliate->parentAffiliateId === null ? null : $profiles->lock($affiliate->parentAffiliateId, $connectionIdentity, includeGlobal: $owner === null);
                    $depth = 0;
                    $visited = [$affiliate->reference->id => true];

                    foreach ($resolvedLevels as $levelConfig) {
                        $depth++;

                        if (! $current || isset($visited[$current->reference->id])) {
                            break;
                        }

                        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
                            && ($current->reference->ownerType !== $ownerType
                                || ($current->reference->ownerId === null ? null : (string) $current->reference->ownerId) !== $ownerId)) {
                            break;
                        }

                        $visited[$current->reference->id] = true;

                        if (! $current->commercial) {
                            $current = $current->parentAffiliateId === null ? null : $profiles->lock($current->parentAffiliateId, $connectionIdentity, includeGlobal: $owner === null);

                            continue;
                        }

                        $portion = app(CommissionPricing::class)->clamp(self::resolvePortion($conversionData->commissionMinor, $levelConfig));

                        if ($portion > 0) {
                            $uplineOwner = OwnerContext::fromTypeAndId(
                                $current->reference->ownerType,
                                $current->reference->ownerId === null ? null : (string) $current->reference->ownerId,
                            );

                            $uplineData = OwnerContext::withOwner($uplineOwner, function () use ($current, $conversionData, $attributionId, $autoApprove, $statusEnum, $depth, $levelConfig, $portion, $base): AffiliateConversionData {
                                $model = new AffiliateConversion([
                                    'affiliate_id' => $current->reference->id,
                                    'affiliate_code' => $current->code,
                                    'affiliate_attribution_id' => $attributionId,
                                    'affiliate_program_id' => $base->program_policy_version_id !== null ? $base->affiliate_program_id : null,
                                    'program_policy_version_id' => $base->program_policy_version_id,
                                    'mature_at' => $base->program_policy_version_id !== null ? $base->mature_at : null,
                                    'qualified_at' => $base->program_policy_version_id !== null ? $base->qualified_at : null,
                                    'subject_type' => $conversionData->subjectType,
                                    'subject_key' => $conversionData->subjectKey,
                                    'subject_instance' => $conversionData->subjectInstance,
                                    'subject_title_snapshot' => $conversionData->subjectTitleSnapshot,
                                    'voucher_code' => $conversionData->voucherCode,
                                    'external_reference' => $conversionData->externalReference,
                                    'conversion_type' => $conversionData->conversionType,
                                    'subtotal_minor' => 0,
                                    'value_minor' => 0,
                                    'commission_minor' => $portion,
                                    'commission_currency' => $conversionData->commissionCurrency,
                                    'status' => $base->program_policy_version_id !== null ? $base->status::class : ($autoApprove ? ApprovedConversion::class : $statusEnum::class),
                                    'channel' => 'upline',
                                    'metadata' => [
                                        'upline_of' => $conversionData->affiliateId,
                                        'level' => $depth,
                                        'weight' => self::resolveWeight($levelConfig),
                                        'base_conversion' => $conversionData->id,
                                        'qualification_event' => $base->metadata['qualification_event'] ?? null,
                                    ],
                                    'occurred_at' => $base->program_policy_version_id !== null ? $base->occurred_at : CarbonImmutable::now(),
                                    'approved_at' => $base->program_policy_version_id !== null ? $base->approved_at : ($autoApprove ? CarbonImmutable::now() : null),
                                ]);
                                $model->forceFill([
                                    'owner_type' => $current->reference->ownerType,
                                    'owner_id' => $current->reference->ownerId,
                                ]);
                                if (! $model->save()) {
                                    throw new LogicException('Upline conversion persistence was cancelled.');
                                }

                                $this->accounting->handle($model);

                                return $model->toData();
                            });

                            if ($uplineData !== null) {
                                $connection->afterCommit(function () use ($uplineData): void {
                                    if ((bool) config('affiliates.events.dispatch_conversion', true)) {
                                        $this->events->dispatch(new AffiliateConversionRecorded($uplineData));
                                    }

                                    if ((bool) config('affiliates.events.dispatch_webhooks', true)) {
                                        $this->webhooks->dispatch('conversion', $uplineData->toArray());
                                    }
                                });
                            }
                        }

                        $current = $current->parentAffiliateId === null ? null : $profiles->lock($current->parentAffiliateId, $connectionIdentity, includeGlobal: $owner === null);
                    }
                });
            }
        }, attempts: 3);
    }

    /**
     * @param  int  $commissionMinor  Base commission in cents
     * @param  array{type?: mixed, value?: mixed, share?: mixed}|float  $levelConfig  Level configuration
     */
    private static function resolvePortion(int $commissionMinor, array | float $levelConfig): int
    {
        if (is_array($levelConfig)) {
            $type = $levelConfig['type'] ?? null;

            if ($type === 'fixed') {
                return (int) ($levelConfig['value'] ?? 0);
            }

            if ($type === 'percentage') {
                return (int) round($commissionMinor * ((float) ($levelConfig['value'] ?? 0) / 100));
            }

            if (array_key_exists('share', $levelConfig) && is_numeric($levelConfig['share'])) {
                return (int) round($commissionMinor * (float) $levelConfig['share']);
            }

            return 0;
        }

        return (int) round($commissionMinor * (float) $levelConfig);
    }

    /**
     * @param  array{type?: mixed, value?: mixed, share?: mixed}|float  $levelConfig
     */
    private static function resolveWeight(array | float $levelConfig): float | int
    {
        if (is_array($levelConfig)) {
            $type = $levelConfig['type'] ?? null;

            if ($type === 'fixed') {
                return (int) ($levelConfig['value'] ?? 0);
            }

            if ($type === 'percentage') {
                return (float) ($levelConfig['value'] ?? 0);
            }

            if (array_key_exists('share', $levelConfig) && is_numeric($levelConfig['share'])) {
                return (float) $levelConfig['share'];
            }

            return 0.0;
        }

        return (float) $levelConfig;
    }
}

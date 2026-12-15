<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Actions;

use AIArmada\Affiliates\Contracts\PayoutProcessorRegistry;
use AIArmada\Affiliates\Exceptions\PayoutCompletionBlockedException;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutReversal;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutEvent;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutMethod;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutOperation;
use AIArmada\Affiliates\Features\Payouts\Queries\PayoutOperationQuery;
use AIArmada\Affiliates\Features\Payouts\Queries\PayoutRequestQuery;
use AIArmada\Affiliates\Features\Payouts\States\FailedPayout;
use AIArmada\Affiliates\Features\Payouts\States\ProcessingPayout;
use AIArmada\Affiliates\Support\PayoutRouting;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

final readonly class ReverseStripePayout implements PayoutReversal
{
    public function __construct(
        private PayoutProcessorRegistry $processors,
        private UpdatePayoutStatus $updatePayoutStatus,
    ) {}

    public function reverse(string $payoutId): bool
    {
        $connection = (new AffiliatePayout)->getConnection();

        if ($connection !== (new AffiliatePayoutOperation)->getConnection()
            || $connection !== (new AffiliatePayoutEvent)->getConnection()
            || $connection !== (new AffiliatePayoutMethod)->getConnection()) {
            throw new LogicException('Payout reversal requires a shared database connection.');
        }

        $claim = $connection->transaction(function () use ($payoutId): array {
            $payout = AffiliatePayout::query()
                ->forOwner(includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal())
                ->lockForUpdate()
                ->findOrFail($payoutId);

            return OwnerContext::withOwner($this->ownerContext($payout), function () use ($payout): array {
                $operation = PayoutOperationQuery::forPayout($payout, $payout->owner)->lockForUpdate()->first();

                if (! $operation instanceof AffiliatePayoutOperation) {
                    return ['result' => false];
                }

                if (! PayoutOperationQuery::matchesPayout($payout, $operation) || $operation->provider_method_type !== 'stripe_connect' || $operation->provider_route_reference === null) {
                    return ['result' => false];
                }

                if ($operation->status === 'reversed') {
                    return ['result' => true];
                }

                if (! $payout->status->equals(ProcessingPayout::class)) {
                    return ['result' => false];
                }

                if (! in_array($operation->status, ['submitting', 'submitted', 'unknown', 'reversing'], true)) {
                    return ['result' => false];
                }

                if ($operation->lease_expires_at?->isFuture()) {
                    return ['result' => false];
                }

                $reference = $payout->external_reference ?? $operation->provider_reference;
                if ($reference === null || mb_trim($reference) === ''
                    || ($payout->external_reference !== null && $operation->provider_reference !== null
                        && $payout->external_reference !== $operation->provider_reference)) {
                    return ['result' => false];
                }

                $method = AffiliatePayoutMethod::query()->where('affiliate_id', $operation->affiliate_id)
                    ->where('is_default', true)->orderBy('id')->lockForUpdate()->first();
                if ($method === null || $method->type->value !== $operation->provider_method_type
                    || hash('sha256', json_encode([$method->getKey(), $method->details], JSON_THROW_ON_ERROR)) !== $operation->provider_method_fingerprint) {
                    return ['result' => false];
                }

                if (! $operation->forceFill([
                    'status' => 'reversing',
                    'last_error_code' => null,
                    'lease_expires_at' => CarbonImmutable::now()->addMinutes(5),
                ])->save()) {
                    throw new LogicException('Payout reversal claim write was cancelled.');
                }

                return [
                    'request' => PayoutRequestQuery::fromPayout($payout, $method->details),
                    'lease' => $operation->fresh()?->lease_expires_at?->toISOString(),
                ];
            });
        }, attempts: 3);

        if (array_key_exists('result', $claim)) {
            return $claim['result'];
        }

        $cancelled = PayoutRouting::processor($claim['request'], $this->processors)->cancel($claim['request']);
        $transition = null;
        if ($cancelled) {
            $preview = AffiliatePayout::query()->withoutOwnerScope()->findOrFail($payoutId);
            try {
                $transition = OwnerContext::withOwner($this->ownerContext($preview), fn () => $this->updatePayoutStatus->prepare(
                    $preview,
                    FailedPayout::value(),
                    'Provider transfer reversed.',
                    ['provider' => 'stripe', 'provider_status' => 'reversed'],
                    providerLease: $claim['lease'],
                    providerReference: $claim['request']->externalReference,
                ));
            } catch (PayoutCompletionBlockedException) {
                $cancelled = false;
            }
        }

        return $connection->transaction(function () use ($payoutId, $claim, $cancelled, $transition): bool {
            $payout = AffiliatePayout::query()->withoutOwnerScope()->lockForUpdate()->findOrFail($payoutId);

            return OwnerContext::withOwner($this->ownerContext($payout), function () use ($payout, $claim, $cancelled, $transition): bool {
                $operation = PayoutOperationQuery::forPayout($payout, $payout->owner)->lockForUpdate()->first();

                if (! $operation instanceof AffiliatePayoutOperation) {
                    return false;
                }

                if (! PayoutOperationQuery::matchesPayout($payout, $operation) || $operation->provider_method_type !== 'stripe_connect' || $operation->provider_route_reference === null) {
                    return false;
                }

                if ($operation->status === 'reversed') {
                    return true;
                }

                if ($operation->payer_reference !== $claim['request']->payerReference || $operation->provider_route_reference !== $claim['request']->providerRouteReference) {
                    return false;
                }

                if ($operation->status !== 'reversing' || $operation->lease_expires_at?->toISOString() !== $claim['lease']) {
                    return false;
                }

                $reference = $payout->external_reference ?? $operation->provider_reference;
                if ($reference !== $claim['request']->externalReference
                    || ($payout->external_reference !== null && $operation->provider_reference !== null
                        && $payout->external_reference !== $operation->provider_reference)) {
                    return false;
                }

                if (! $cancelled) {
                    if (! $operation->forceFill([
                        'last_error_code' => 'REVERSAL_OUTCOME_UNKNOWN',
                        'lease_expires_at' => null,
                    ])->save()) {
                        throw new LogicException('Payout reversal outcome write was cancelled.');
                    }

                    return false;
                }

                if ($transition === null) {
                    throw new PayoutCompletionBlockedException('Prepared payout reversal evidence is missing.');
                }

                $transition();

                if (! $operation->refresh()->forceFill([
                    'status' => 'reversed',
                    'last_error_code' => null,
                    'lease_expires_at' => null,
                ])->save()) {
                    throw new LogicException('Payout reversal completion write was cancelled.');
                }

                return true;
            });
        }, attempts: 3);
    }

    private function ownerContext(AffiliatePayout $payout): ?Model
    {
        return OwnerContext::fromTypeAndId($payout->owner_type, $payout->owner_id);
    }
}

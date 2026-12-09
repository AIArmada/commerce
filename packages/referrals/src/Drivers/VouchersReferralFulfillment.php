<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Drivers;

use AIArmada\Referrals\Contracts\ReferralRewardFulfillment;
use AIArmada\Referrals\Contracts\ReferralVoucherPort;
use AIArmada\Referrals\Data\ReferralFulfillmentResult;
use AIArmada\Referrals\Data\ReferralRewardContext;
use AIArmada\Referrals\Data\ReferralVoucherSnapshot;
use Throwable;

final class VouchersReferralFulfillment implements ReferralRewardFulfillment
{
    public function __construct(private readonly ReferralVoucherPort $vouchers) {}

    public function fulfill(ReferralRewardContext $reward): ReferralFulfillmentResult
    {
        if (! $this->vouchers->creatorAvailable()) {
            return ReferralFulfillmentResult::failed('The vouchers package public API is unavailable.');
        }

        if ($reward->connectionName === '' || $this->vouchers->connectionName() !== $reward->connectionName) {
            return ReferralFulfillmentResult::failed('Voucher referral fulfilment requires a shared database connection.');
        }

        $code = 'REF' . mb_strtoupper(mb_substr(hash('sha256', $reward->idempotencyKey), 0, 24));
        $marker = 'referrals_reward_idempotency_key';

        try {
            $existing = $this->vouchers->findByCode($code, $reward->ownerType, $reward->ownerId);
        } catch (Throwable $exception) {
            report($exception);

            return ReferralFulfillmentResult::failed('The referral voucher owner context could not be resolved.');
        }

        if ($existing !== null) {
            if (is_array($existing->metadata)
                && ($existing->metadata[$marker] ?? null) === $reward->idempotencyKey
                && $this->isSingleUse($existing)
                && $this->isBoundToBeneficiary($existing, $reward)
                && $this->matchesFrozenValue($existing, $reward)) {
                if (! $existing->redeemable) {
                    return ReferralFulfillmentResult::failed('The deterministic referral voucher exists but is no longer redeemable.');
                }

                return ReferralFulfillmentResult::fulfilled($code);
            }

            return ReferralFulfillmentResult::failed('The deterministic referral voucher code is already used by a voucher that is not a single-use voucher bound to the frozen beneficiary.');
        }

        $spec = $reward->spec;
        $data = is_array($spec['voucher'] ?? null) ? $spec['voucher'] : [];
        $data['code'] = $code;
        unset($data['owner_type'], $data['owner_id']);

        $currency = $reward->currency;
        $value = $reward->amountMinor ?? ($spec['voucher']['value'] ?? null);

        if ($currency === null || $currency === '') {
            return ReferralFulfillmentResult::failed('Voucher rewards require a frozen currency.');
        }

        if (! is_int($value) || $value < 0) {
            return ReferralFulfillmentResult::failed('Voucher rewards require a frozen integer value.');
        }

        $data['currency'] = $currency;
        $data['value'] = $value;
        $data['usage_limit'] = 1;
        $data['usage_limit_per_user'] = 1;

        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $metadata[$marker] = $reward->idempotencyKey;
        $metadata['assignee'] = [
            'type' => (string) $reward->beneficiaryType,
            'id' => (string) $reward->beneficiaryId,
        ];
        $data['metadata'] = $metadata;

        try {
            $creation = $this->vouchers->create($data, $reward->ownerType, $reward->ownerId);

            if ($creation->handleMissing) {
                return ReferralFulfillmentResult::failed('The vouchers create action does not expose its public handle method.');
            }

            if ($creation->code === null) {
                return ReferralFulfillmentResult::failed('The voucher creator did not return voucher data.');
            }
        } catch (Throwable $exception) {
            report($exception);

            return ReferralFulfillmentResult::failed('Voucher issuance failed.');
        }

        return ReferralFulfillmentResult::fulfilled($creation->code);
    }

    public function reverse(ReferralRewardContext $reward, string $reason): ReferralFulfillmentResult
    {
        $code = $reward->externalReference;

        if (! is_string($code) || $code === '' || ! $this->vouchers->expiryAvailable()) {
            return ReferralFulfillmentResult::failed('Voucher reversal requires an issued voucher code and the vouchers package.');
        }

        if ($reward->connectionName === '' || $this->vouchers->connectionName() !== $reward->connectionName) {
            return ReferralFulfillmentResult::failed('Voucher referral fulfilment requires a shared database connection.');
        }

        try {
            $voucher = $this->vouchers->findByCode($code, $reward->ownerType, $reward->ownerId);
        } catch (Throwable $exception) {
            report($exception);

            return ReferralFulfillmentResult::failed('The referral voucher owner context could not be resolved.');
        }

        if ($voucher === null) {
            return ReferralFulfillmentResult::failed('The issued referral voucher could not be found.');
        }

        if (! is_array($voucher->metadata)
            || ($voucher->metadata['referrals_reward_idempotency_key'] ?? null) !== $reward->idempotencyKey
            || ! $this->isSingleUse($voucher)
            || ! $this->isBoundToBeneficiary($voucher, $reward)
            || ! $this->matchesFrozenValue($voucher, $reward)) {
            return ReferralFulfillmentResult::failed('The issued voucher does not belong to this referral reward.');
        }

        if ($voucher->expired) {
            return ReferralFulfillmentResult::fulfilled($code);
        }

        try {
            $expiry = $this->vouchers->expire($code, $reward->ownerType, $reward->ownerId);
        } catch (Throwable $exception) {
            report($exception);

            return ReferralFulfillmentResult::failed('Voucher expiry failed.');
        }

        if ($expiry->handleMissing) {
            return ReferralFulfillmentResult::failed('The vouchers expire action does not expose its public handle method.');
        }

        if (! $expiry->expired) {
            return ReferralFulfillmentResult::failed('Voucher expiry did not expire the referral voucher.');
        }

        return ReferralFulfillmentResult::fulfilled($code);
    }

    private function isSingleUse(ReferralVoucherSnapshot $voucher): bool
    {
        return $voucher->usageLimit === 1 && $voucher->usageLimitPerUser === 1;
    }

    private function isBoundToBeneficiary(ReferralVoucherSnapshot $voucher, ReferralRewardContext $reward): bool
    {
        if (! is_array($voucher->metadata) || ! is_array($voucher->metadata['assignee'] ?? null)) {
            return false;
        }

        $assignee = $voucher->metadata['assignee'];

        return ($assignee['type'] ?? null) === (string) $reward->beneficiaryType
            && (string) ($assignee['id'] ?? '') === (string) $reward->beneficiaryId;
    }

    private function matchesFrozenValue(ReferralVoucherSnapshot $voucher, ReferralRewardContext $reward): bool
    {
        $spec = $reward->spec['voucher'] ?? [];
        $expectedValue = $reward->amountMinor ?? ($spec['value'] ?? null);

        return is_int($expectedValue)
            && (int) $voucher->value === $expectedValue
            && $voucher->type === ($spec['type'] ?? null)
            && $voucher->currency === $reward->currency;
    }
}

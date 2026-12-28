<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Drivers;

use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\Rewards\Contracts\RewardBenefitCouponFulfillment;
use AIArmada\Rewards\Data\RewardCouponGrant;
use AIArmada\Rewards\Data\RewardCouponTerms;
use AIArmada\Rewards\Exceptions\RewardCouponRevocationRejected;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use AIArmada\Vouchers\Exceptions\InvalidVoucherException;
use AIArmada\Vouchers\Exceptions\VoucherNotFoundException;
use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Throwable;

/**
 * Optional aiarmada/vouchers coupon fulfillment adapter for benefit grants.
 *
 * Issuance is replay-safe: the voucher code is derived from the grant key,
 * an existing matching voucher is reused, and the wallet claim is idempotent.
 * A partial issue (voucher created, wallet write failed) therefore completes
 * on retry without creating a second code. Revocation delegates to the
 * voucher-owned atomic revoke, which serializes against usage on the voucher
 * row instead of taking a lock outside a transaction.
 */
final class VouchersRewardBenefitCouponFulfillment implements RewardBenefitCouponFulfillment
{
    public function issue(RewardCouponGrant $grant, RewardCouponTerms $item, CarbonImmutable $decided): string
    {
        $this->assertOutsideTransaction('Coupon issuance');

        if (! \interface_exists('AIArmada\\Vouchers\\Features\\Lifecycle\\Api\\VoucherCreator')) {
            throw new InvalidArgumentException('The vouchers package public API is unavailable.');
        }

        $createActionClass = 'AIArmada\\Vouchers\\Features\\Lifecycle\\Api\\VoucherCreator';

        if (! \interface_exists('AIArmada\\Vouchers\\Features\\Wallet\\Api\\WalletClaim')) {
            throw new InvalidArgumentException('The vouchers package public API is unavailable.');
        }

        $addToWalletClass = 'AIArmada\\Vouchers\\Features\\Wallet\\Api\\WalletClaim';

        if (! \class_exists('AIArmada\\Vouchers\\Features\\Lifecycle\\Models\\Voucher')) {
            throw new InvalidArgumentException('The vouchers package public API is unavailable.');
        }

        $voucherClass = 'AIArmada\\Vouchers\\Features\\Lifecycle\\Models\\Voucher';

        $config = $item->fulfillmentConfig['voucher'] ?? null;

        if (! is_array($config)) {
            throw new InvalidArgumentException('Coupon fulfillment requires frozen voucher terms on the catalog item.');
        }

        $holder = $this->resolveRecipientModel((string) $grant->recipientType, (string) $grant->recipientId);

        if (! $holder instanceof Model) {
            throw new InvalidArgumentException('Coupon recipient account is missing or unsupported.');
        }

        $code = self::codeFor($grant);
        $value = $this->fixedValue($config, $grant);

        $voucher = $this->findVoucher($voucherClass, $code);

        if (! $voucher instanceof Model) {
            try {
                app($createActionClass)->handle([
                    'code' => $code,
                    'name' => mb_substr((string) $item->title, 0, 120),
                    'type' => 'fixed',
                    'value' => $value,
                    'currency' => (string) $config['currency'],
                    'usage_limit' => 1,
                    'usage_limit_per_user' => 1,
                    'starts_at' => $decided,
                    'expires_at' => $item->expiresAt,
                    'description' => 'Reward benefit grant ' . $grant->grantKey,
                    'metadata' => [
                        'assignee' => [
                            'type' => (string) $grant->recipientType,
                            'id' => (string) $grant->recipientId,
                        ],
                        'grant_key' => (string) $grant->grantKey,
                    ],
                ]);
            } catch (QueryException $exception) {
                $voucher = $this->findVoucher($voucherClass, $code);

                if (! $voucher instanceof Model) {
                    throw $exception;
                }
            }

            $voucher = $this->findVoucher($voucherClass, $code);

            if (! $voucher instanceof Model) {
                throw new InvalidArgumentException('Coupon issuance did not persist the expected voucher.');
            }
        }

        $this->assertMatchingVoucher($voucher, $grant, $value, (string) $config['currency']);

        app($addToWalletClass)->handle($code, EloquentRecordReference::fromModel($holder) ?? throw new InvalidArgumentException('Wallet holder must be persisted.'), [
            'grant_key' => (string) $grant->grantKey,
            'benefit_key' => (string) $item->benefitKey,
        ]);

        return (string) $voucher->getAttribute('code');
    }

    public function assertCanonicalUsage(RewardCouponGrant $grant, array $useEvidence): void
    {
        if (! \class_exists('AIArmada\\Vouchers\\Features\\Lifecycle\\Models\\Voucher')) {
            throw new InvalidArgumentException('The vouchers package models are unavailable.');
        }

        $voucherClass = 'AIArmada\\Vouchers\\Features\\Lifecycle\\Models\\Voucher';

        if (! \class_exists('AIArmada\\Vouchers\\Features\\Lifecycle\\Models\\VoucherUsage')) {
            throw new InvalidArgumentException('The vouchers package models are unavailable.');
        }

        $usageClass = 'AIArmada\\Vouchers\\Features\\Lifecycle\\Models\\VoucherUsage';

        /** @var Model|null $voucher */
        $voucher = $voucherClass::query()
            ->where('code', (string) $grant->externalReference)
            ->lockForUpdate()
            ->first();

        if (! $voucher instanceof Model) {
            throw new InvalidArgumentException('Issued coupon is missing; refusing consumption.');
        }

        $this->assertVoucherIdentity($voucher, $grant);

        $usageId = $useEvidence['voucher_usage_id'] ?? null;

        if (is_string($usageId) && $usageId !== '') {
            /** @var Model|null $usage */
            $usage = $usageClass::query()
                ->whereKey($usageId)
                ->where('voucher_id', $voucher->getKey())
                ->lockForUpdate()
                ->first();

            if (! $usage instanceof Model) {
                throw new InvalidArgumentException('No canonical usage exists for the issued coupon; refusing consumption.');
            }
        } else {
            $matches = $usageClass::query()
                ->where('voucher_id', $voucher->getKey())
                ->where('redeemed_by_type', (string) $grant->recipientType)
                ->where('redeemed_by_id', (string) $grant->recipientId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($matches->isEmpty()) {
                throw new InvalidArgumentException('No canonical usage exists for the issued coupon; refusing consumption.');
            }

            if ($matches->count() > 1) {
                throw new InvalidArgumentException('Several usages exist for the issued coupon; cite the voucher_usage_id explicitly.');
            }

            /** @var Model $usage */
            $usage = $matches->firstOrFail();
        }

        if ((string) $usage->getAttribute('redeemed_by_type') !== (string) $grant->recipientType
            || (string) $usage->getAttribute('redeemed_by_id') !== (string) $grant->recipientId
        ) {
            throw new InvalidArgumentException('The cited usage was not redeemed by the grant recipient; refusing consumption.');
        }
    }

    public function assertRevocable(RewardCouponGrant $grant): void
    {
        $this->assertOutsideTransaction('Coupon revocation');

        if (! \interface_exists('AIArmada\\Vouchers\\Features\\Lifecycle\\Api\\VoucherRevocation')) {
            throw new InvalidArgumentException('The vouchers package public API is unavailable.');
        }

        if (! \class_exists('AIArmada\\Vouchers\\Features\\Lifecycle\\Models\\Voucher')) {
            throw new InvalidArgumentException('The vouchers package models are unavailable.');
        }

        $voucherClass = 'AIArmada\\Vouchers\\Features\\Lifecycle\\Models\\Voucher';

        if (! \class_exists('AIArmada\\Vouchers\\Features\\Lifecycle\\Models\\VoucherUsage')) {
            throw new InvalidArgumentException('The vouchers package models are unavailable.');
        }

        $usageClass = 'AIArmada\\Vouchers\\Features\\Lifecycle\\Models\\VoucherUsage';

        /** @var Model|null $voucher */
        $voucher = $voucherClass::query()
            ->where('code', (string) $grant->externalReference)
            ->first();

        if (! $voucher instanceof Model) {
            throw RewardCouponRevocationRejected::because('the issued coupon is missing.');
        }

        $this->assertVoucherIdentity($voucher, $grant);

        if ($usageClass::query()->where('voucher_id', $voucher->getKey())->exists()) {
            throw RewardCouponRevocationRejected::because('the coupon was already used.');
        }
    }

    public function revoke(RewardCouponGrant $grant): void
    {
        $this->assertOutsideTransaction('Coupon revocation');

        if (! \interface_exists('AIArmada\\Vouchers\\Features\\Lifecycle\\Api\\VoucherRevocation')) {
            throw new InvalidArgumentException('The vouchers package public API is unavailable.');
        }

        $revokeActionClass = 'AIArmada\\Vouchers\\Features\\Lifecycle\\Api\\VoucherRevocation';

        $this->assertRevocable($grant);

        try {
            app($revokeActionClass)->handle((string) $grant->externalReference);
        } catch (Throwable $exception) {
            if ($this->isVoucherRejection($exception)) {
                throw RewardCouponRevocationRejected::because($exception->getMessage(), $exception);
            }

            throw $exception;
        }
    }

    public static function codeFor(RewardCouponGrant $grant): string
    {
        return 'RB-' . mb_strtoupper(mb_substr(hash('sha256', (string) $grant->grantKey), 0, 12));
    }

    /**
     * @param  class-string<Model>  $voucherClass
     */
    private function findVoucher(string $voucherClass, string $code): ?Model
    {
        /** @var Model|null $voucher */
        $voucher = $voucherClass::query()
            ->where('code', $code)
            ->first();

        return $voucher;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function fixedValue(array $config, RewardCouponGrant $grant): int
    {
        $unit = $config['value'] ?? null;
        $currency = $config['currency'] ?? null;

        if (! is_int($unit) && ! (is_string($unit) && ctype_digit($unit))) {
            throw new InvalidArgumentException('Coupon fulfillment requires an integer fixed value.');
        }

        if ((int) $unit <= 0) {
            throw new InvalidArgumentException('Coupon fulfillment requires a positive fixed value.');
        }

        if (! is_string($currency) || ! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException('Coupon fulfillment requires a three-letter currency.');
        }

        if ((int) $grant->quantity <= 0) {
            throw new InvalidArgumentException('Coupon fulfillment requires a positive quantity.');
        }

        return (int) $unit * (int) $grant->quantity;
    }

    private function assertMatchingVoucher(Model $voucher, RewardCouponGrant $grant, int $value, string $currency): void
    {
        $metadata = $voucher->getAttribute('metadata');

        if (! is_array($metadata)
            || (string) ($metadata['grant_key'] ?? '') !== (string) $grant->grantKey
            || (string) data_get($metadata, 'assignee.type') !== (string) $grant->recipientType
            || (string) data_get($metadata, 'assignee.id') !== (string) $grant->recipientId
        ) {
            throw new InvalidArgumentException('Coupon code collides with a voucher issued for different frozen terms; refusing the replay.');
        }

        $type = $voucher->getAttribute('type');
        $type = $type instanceof BackedEnum ? (string) $type->value : (string) $type;

        if ($type !== 'fixed'
            || (int) $voucher->getAttribute('value') !== $value
            || mb_strtoupper((string) $voucher->getAttribute('currency')) !== mb_strtoupper($currency)
        ) {
            throw new InvalidArgumentException('Coupon code collides with a voucher for different frozen terms; refusing the replay.');
        }
    }

    private function assertVoucherIdentity(Model $voucher, RewardCouponGrant $grant): void
    {
        $metadata = $voucher->getAttribute('metadata');

        if (! is_array($metadata)
            || (string) ($metadata['grant_key'] ?? '') !== (string) $grant->grantKey
            || (string) data_get($metadata, 'assignee.type') !== (string) $grant->recipientType
            || (string) data_get($metadata, 'assignee.id') !== (string) $grant->recipientId
        ) {
            throw new InvalidArgumentException('Issued coupon does not belong to this benefit grant.');
        }
    }

    private function isVoucherRejection(Throwable $exception): bool
    {
        return $exception instanceof InvalidVoucherException
            || $exception instanceof VoucherNotFoundException;
    }

    private function assertOutsideTransaction(string $operation): void
    {
        RewardLedgerEntries::assertOutsideTransaction($operation);
    }

    private function resolveRecipientModel(string $recipientType, string $recipientId): ?Model
    {
        $class = Relation::getMorphedModel($recipientType) ?? $recipientType;

        if (! class_exists($class) && $recipientType === 'user') {
            $configured = config('auth.providers.users.model');
            $class = is_string($configured) ? $configured : $class;
        }

        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        return $class::query()->whereKey($recipientId)->first();
    }
}

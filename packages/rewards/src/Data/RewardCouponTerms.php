<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Data;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class RewardCouponTerms
{
    /** @param array<string, mixed>|null $fulfillmentConfig */
    public function __construct(
        public string $benefitKey,
        public string $title,
        public ?array $fulfillmentConfig,
        public ?CarbonImmutable $expiresAt,
    ) {}

    public function assertValidVoucherTerms(): void
    {
        $config = $this->fulfillmentConfig['voucher'] ?? null;

        if (! is_array($config)) {
            throw new InvalidArgumentException('Coupon fulfillment requires frozen voucher terms on the catalog item.');
        }

        $value = $config['value'] ?? null;

        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            throw new InvalidArgumentException('Coupon fulfillment requires an integer fixed value.');
        }

        if ((int) $value <= 0) {
            throw new InvalidArgumentException('Coupon fulfillment requires a positive fixed value.');
        }

        $currency = $config['currency'] ?? null;

        if (! is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException('Coupon fulfillment requires a three-letter currency.');
        }
    }

    public function voucherValueFor(int $quantity): int
    {
        $this->assertValidVoucherTerms();

        if ($quantity <= 0) {
            throw new InvalidArgumentException('Coupon fulfillment requires a positive quantity.');
        }

        return (int) ($this->fulfillmentConfig['voucher']['value'] ?? throw new InvalidArgumentException('Missing voucher value.')) * $quantity;
    }

    public function voucherCurrency(): string
    {
        $this->assertValidVoucherTerms();

        return (string) ($this->fulfillmentConfig['voucher']['currency'] ?? throw new InvalidArgumentException('Missing voucher currency.'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toSnapshot(): array
    {
        $this->assertValidVoucherTerms();

        return [
            'benefit_key' => $this->benefitKey,
            'title' => $this->title,
            'fulfillment_config' => $this->fulfillmentConfig,
            'expires_at' => $this->expiresAt?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public static function fromSnapshot(array $snapshot): self
    {
        $config = $snapshot['fulfillment_config'] ?? null;
        $expiresAt = $snapshot['expires_at'] ?? null;

        return new self(
            benefitKey: (string) ($snapshot['benefit_key'] ?? ''),
            title: (string) ($snapshot['title'] ?? ''),
            fulfillmentConfig: is_array($config) ? $config : null,
            expiresAt: is_string($expiresAt) && $expiresAt !== '' ? CarbonImmutable::parse($expiresAt) : null,
        );
    }
}

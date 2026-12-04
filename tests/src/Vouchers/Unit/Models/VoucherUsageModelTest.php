<?php

declare(strict_types=1);

use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

describe('VoucherUsage Model', function (): void {
    describe('class structure', function (): void {

        it('has timestamps disabled', function (): void {
            $usage = new VoucherUsage;
            expect($usage->timestamps)->toBeFalse();
        });
    });

    describe('fillable attributes', function (): void {
        it('has correct fillable fields', function (): void {
            $usage = new VoucherUsage;
            $expected = [
                'voucher_id',
                'idempotency_key',
                'discount_amount',
                'currency',
                'channel',
                'notes',
                'metadata',
                'redeemed_by_type',
                'redeemed_by_id',
                'used_at',
                'target_definition',
            ];

            expect($usage->getFillable())->toBe($expected);
        });

        it('can be mass assigned', function (): void {
            $usage = new VoucherUsage([
                'voucher_id' => 'voucher-123',
                'idempotency_key' => 'usage-123',
                'discount_amount' => 1500,
                'currency' => 'MYR',
                'channel' => VoucherUsage::CHANNEL_AUTOMATIC,
                'notes' => 'Applied at checkout',
                'metadata' => ['order_id' => 'order-456'],
                'redeemed_by_type' => 'App\\Models\\User',
                'redeemed_by_id' => 'user-789',
                'used_at' => '2025-01-15 10:30:00',
                'target_definition' => ['products' => ['sku-1', 'sku-2']],
            ]);

            expect($usage->voucher_id)->toBe('voucher-123')
                ->and($usage->idempotency_key)->toBe('usage-123')
                ->and($usage->discount_amount)->toBe(1500)
                ->and($usage->currency)->toBe('MYR')
                ->and($usage->channel)->toBe(VoucherUsage::CHANNEL_AUTOMATIC)
                ->and($usage->notes)->toBe('Applied at checkout')
                ->and($usage->metadata)->toBe(['order_id' => 'order-456'])
                ->and($usage->redeemed_by_type)->toBe('App\\Models\\User')
                ->and($usage->redeemed_by_id)->toBe('user-789')
                ->and($usage->target_definition)->toBe(['products' => ['sku-1', 'sku-2']]);
        });

        it('allows nullable fields to be null', function (): void {
            $usage = new VoucherUsage([
                'voucher_id' => 'voucher-123',
                'discount_amount' => 1000,
                'currency' => 'MYR',
                'channel' => VoucherUsage::CHANNEL_AUTOMATIC,
                'used_at' => now(),
            ]);

            expect($usage->notes)->toBeNull()
                ->and($usage->metadata)->toBeNull()
                ->and($usage->redeemed_by_type)->toBeNull()
                ->and($usage->redeemed_by_id)->toBeNull()
                ->and($usage->target_definition)->toBeNull();
        });
    });

    describe('relationships', function (): void {
        it('defines voucher relationship as BelongsTo', function (): void {
            $usage = new VoucherUsage;
            $relation = $usage->voucher();

            expect($relation)->toBeInstanceOf(BelongsTo::class)
                ->and($relation->getRelated())->toBeInstanceOf(Voucher::class);
        });
    });

    it('preserves channel values and identifies manual redemption', function (): void {
        expect(VoucherUsage::CHANNEL_AUTOMATIC)->toBe('automatic')
            ->and(VoucherUsage::CHANNEL_MANUAL)->toBe('manual')
            ->and(VoucherUsage::CHANNEL_API)->toBe('api');

        foreach ([
            VoucherUsage::CHANNEL_AUTOMATIC => false,
            VoucherUsage::CHANNEL_MANUAL => true,
            VoucherUsage::CHANNEL_API => false,
        ] as $channel => $manual) {
            $usage = new VoucherUsage(['channel' => $channel]);

            expect($usage->isManual())->toBe($manual);
        }
    });

    describe('casts', function (): void {

        it('casts discount_amount to integer', function (): void {
            $usage = new VoucherUsage;
            $usage->discount_amount = '2500';

            expect($usage->discount_amount)->toBeInt()
                ->and($usage->discount_amount)->toBe(2500);
        });

        it('casts metadata to array', function (): void {
            $usage = new VoucherUsage;
            $usage->metadata = ['transaction_id' => 'txn-001', 'applied_rules' => ['rule1']];

            expect($usage->metadata)->toBeArray()
                ->and($usage->metadata['transaction_id'])->toBe('txn-001');
        });

        it('casts target_definition to array', function (): void {
            $usage = new VoucherUsage;
            $usage->target_definition = ['categories' => ['electronics'], 'min_quantity' => 2];

            expect($usage->target_definition)->toBeArray()
                ->and($usage->target_definition['categories'])->toBe(['electronics']);
        });

        it('casts used_at to datetime', function (): void {
            $usage = new VoucherUsage;
            $usage->used_at = '2025-01-15 14:30:00';

            expect($usage->used_at)->toBeInstanceOf(CarbonImmutable::class)
                ->and($usage->used_at->format('Y-m-d'))->toBe('2025-01-15');
        });
    });

    describe('userIdentifier attribute', function (): void {

        it('returns N/A when no redeemedBy relation', function (): void {
            $usage = new VoucherUsage;
            $usage->redeemed_by_type = null;
            $usage->redeemed_by_id = null;

            expect($usage->user_identifier)->toBe('N/A');
        });

        it('returns email regardless of morph alias', function (): void {
            $usage = new VoucherUsage;
            $usage->redeemed_by_type = 'App\\Models\\Customer';

            $redeemedBy = new class extends Model
            {
                protected $attributes = [
                    'email' => 'customer@example.com',
                ];
            };

            $usage->setRelation('redeemedBy', $redeemedBy);

            expect($usage->user_identifier)->toBe('customer@example.com');
        });

        it('returns order number for order-like morphs without email', function (): void {
            $usage = new VoucherUsage;
            $usage->redeemed_by_type = 'sales_order';

            $redeemedBy = new class extends Model
            {
                protected $attributes = [
                    'order_number' => 'ORD-12345',
                ];
            };

            $usage->setRelation('redeemedBy', $redeemedBy);

            expect($usage->user_identifier)->toBe('ORD-12345');
        });

        it('does not read missing attributes from order-like models', function (): void {
            $usage = new VoucherUsage;
            $usage->redeemed_by_type = 'order';

            $redeemedBy = new class extends Model
            {
                protected $attributes = [
                    'order_number' => 'ORD-99999',
                ];

                public function getAttribute($key): mixed
                {
                    if ($key === 'email') {
                        throw new RuntimeException('email should not be accessed');
                    }

                    return parent::getAttribute($key);
                }
            };

            $usage->setRelation('redeemedBy', $redeemedBy);

            expect($usage->user_identifier)->toBe('ORD-99999');
        });
    });

    describe('isOrderRedemption method', function (): void {
        it('returns true for order-like morph alias', function (): void {
            $usage = new VoucherUsage;
            $usage->redeemed_by_type = 'order';
            $usage->setRelation('redeemedBy', new class extends Model {});

            expect($usage->isOrderRedemption())->toBeTrue();
        });

        it('recognizes checkout redemption from the order metadata with a customer redeemer', function (): void {
            $usage = new VoucherUsage([
                'redeemed_by_type' => 'customer',
                'redeemed_by_id' => 'customer-1',
                'metadata' => ['order_id' => 'order-1'],
            ]);

            expect($usage->isOrderRedemption())->toBeTrue();
        });

        it('returns false when no redeemedBy relation exists', function (): void {
            $usage = new VoucherUsage;
            $usage->redeemed_by_type = 'customer';

            expect($usage->isOrderRedemption())->toBeFalse();
        });
    });

    describe('getTable method', function (): void {
        it('returns table name from config', function (string $table): void {
            config(['vouchers.database.tables.voucher_usage' => $table]);

            $usage = new VoucherUsage;

            expect($usage->getTable())->toBe($table);
        })->with([
            'custom' => ['custom_voucher_usages'],
            'another custom' => ['my_usage_logs'],
            'prefixed' => ['acme_voucher_usage'],
        ]);
    });
});

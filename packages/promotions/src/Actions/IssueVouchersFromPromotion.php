<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Actions;

use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Promotions\Enums\PromotionType;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherCatalog;
use AIArmada\Vouchers\Runtime\VoucherServiceInterface;
use AIArmada\Vouchers\Support\VoucherCodeGenerator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class IssueVouchersFromPromotion
{
    use AsAction;

    public function __construct(
        private ?VoucherServiceInterface $voucherService = null,
        private ?VoucherCatalog $catalog = null,
    ) {}

    /**
     * @param  array<string, mixed>  $overrides
     * @return Collection<int, mixed>
     */
    public function handle(
        Promotion $promotion,
        int $count = 1,
        ?string $codePrefix = null,
        array $overrides = [],
    ): Collection {
        if ($count < 1 || $count > 100) {
            throw new InvalidArgumentException('Voucher issue count must be between 1 and 100.');
        }

        $voucherService = $this->resolveVoucherService();
        $this->assertSharedConnection($promotion);

        return $promotion->getConnection()->transaction(function () use ($count, $codePrefix, $overrides, $promotion, $voucherService): Collection {
            $promotion = Promotion::query()->withoutGlobalScope(OwnerScope::class)->whereKey($promotion->getKey())->lockForUpdate()->firstOrFail();
            $owner = OwnerContext::resolve();
            $ownerScopingEnabled = OwnerScopeConfigFactory::fromConfig('promotions.owner')->enabled
                || OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled;

            if ($promotion->owner_type === null && $promotion->owner_id === null) {
                if ($ownerScopingEnabled && ! OwnerContext::isExplicitGlobal()) {
                    throw new NoCurrentOwnerException('Issuing vouchers from a global promotion requires explicit global context.');
                }
            } elseif ($owner === null
                || $owner->getMorphClass() !== $promotion->owner_type
                || (string) $owner->getKey() !== (string) $promotion->owner_id) {
                throw new AuthorizationException('Promotion is not accessible in the current owner scope.');
            }

            $issued = collect();
            $explicitCode = isset($overrides['code']);
            $attempts = $explicitCode ? 1 : 5;

            for ($sequence = 1; $sequence <= $count; $sequence++) {
                $voucher = null;

                for ($attempt = 1; $attempt <= $attempts; $attempt++) {
                    $payload = array_replace_recursive(
                        $this->buildVoucherPayload($promotion, $sequence, $codePrefix),
                        $overrides,
                    );

                    $payload['usage_limit'] = 1;
                    $payload['promotion_id'] = $promotion->id;
                    $payload['owner_type'] = $promotion->owner_type;
                    $payload['owner_id'] = $promotion->owner_id;

                    if (! isset($payload['code'])) {
                        $payload['code'] = $this->buildVoucherCode($promotion, $sequence, $codePrefix);
                    }

                    try {
                        $voucher = $voucherService->create($payload);

                        break;
                    } catch (UniqueConstraintViolationException $exception) {
                        if ($explicitCode || $attempt === $attempts) {
                            throw $exception;
                        }
                    }
                }

                if ($voucher === null) {
                    throw new LogicException('Unable to generate a unique promotion voucher code.');
                }

                if ($voucher->ownerType !== $promotion->owner_type
                    || ($voucher->ownerId === null) !== ($promotion->owner_id === null)
                    || (string) $voucher->ownerId !== (string) $promotion->owner_id) {
                    throw new AuthorizationException('The issued voucher must belong to the promotion owner.');
                }

                $issued->push($voucher);
            }

            return $issued;
        });
    }

    private function assertSharedConnection(Promotion $promotion): void
    {
        $catalog = $this->catalog;

        if ($catalog === null) {
            throw new RuntimeException('Voucher issuance requires the vouchers package to be installed.');
        }

        if ($catalog->connectionName() !== $promotion->getConnection()->getName()) {
            throw new LogicException('Promotion voucher issuance requires a shared database connection.');
        }
    }

    private function resolveVoucherService(): VoucherServiceInterface
    {
        $voucherService = $this->voucherService;

        if ($voucherService === null) {
            throw new RuntimeException('Voucher issuance requires the vouchers package to be installed.');
        }

        return $voucherService;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildVoucherPayload(Promotion $promotion, int $sequence, ?string $codePrefix): array
    {
        $currency = (string) config('promotions.defaults.currency', config('vouchers.default_currency', 'MYR'));

        return [
            'name' => $promotion->name . ($sequence > 1 ? " #{$sequence}" : ''),
            'description' => $promotion->description,
            'type' => $this->mapVoucherType($promotion->type),
            'value' => $this->mapVoucherValue($promotion),
            'value_config' => null,
            'currency' => $currency,
            'min_cart_value' => $promotion->min_purchase_amount,
            'usage_limit' => 1,
            'starts_at' => $promotion->starts_at,
            'expires_at' => $promotion->ends_at,
            'status' => 'active',
            'owner_type' => $promotion->owner_type,
            'owner_id' => $promotion->owner_id,
            'target_definition' => $this->buildTargetDefinition($promotion),
            'promotion_id' => $promotion->id,
        ];
    }

    private function buildVoucherCode(Promotion $promotion, int $sequence, ?string $codePrefix): string
    {
        $basePrefix = $this->normalizeCodePrefix($codePrefix ?? $promotion->code ?? $promotion->name);
        $randomSuffix = VoucherCodeGenerator::random(8);
        $sequencePrefix = $sequence > 1 ? "{$sequence}-" : '';

        if ($basePrefix === '') {
            return $sequencePrefix . $randomSuffix;
        }

        return "{$basePrefix}-{$sequencePrefix}{$randomSuffix}";
    }

    private function normalizeCodePrefix(string $value): string
    {
        return mb_trim(Str::upper(Str::slug($value, '-')), '-');
    }

    private function mapVoucherType(PromotionType $type): string
    {
        return match ($type) {
            PromotionType::Percentage => 'percentage',
            PromotionType::Fixed => 'fixed',
        };
    }

    private function mapVoucherValue(Promotion $promotion): int
    {
        return match ($promotion->type) {
            PromotionType::Percentage => $promotion->discount_value * 100,
            PromotionType::Fixed => $promotion->discount_value,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildTargetDefinition(Promotion $promotion): ?array
    {
        if (! is_array($promotion->conditions) || $promotion->conditions === []) {
            return null;
        }

        return ['targeting' => $promotion->conditions];
    }
}

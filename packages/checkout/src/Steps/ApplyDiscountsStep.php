<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Steps;

use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Checkout\Data\DiscountCommitment;
use AIArmada\Checkout\Data\DiscountProposal;
use AIArmada\Checkout\Data\StepResult;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\Runtime\DiscountProvider;
use AIArmada\Checkout\Services\DiscountCompositionService;
use AIArmada\Checkout\Support\CheckoutDiscountCommitmentBuffer;
use AIArmada\Checkout\Support\CompositeCartRevalidator;
use Carbon\CarbonImmutable;

final class ApplyDiscountsStep extends AbstractCheckoutStep
{
    public function __construct(
        private readonly ?DiscountProvider $promotionsAdapter = null,
        private readonly ?DiscountProvider $vouchersAdapter = null,
        private readonly ?CartManagerInterface $cartManager = null,
    ) {}

    private function compositionService(bool $forCompensation = false): DiscountCompositionService
    {
        $providers = [];

        if ($this->promotionsAdapter instanceof DiscountProvider
            && ($forCompensation || config('checkout.integrations.promotions.enabled', true))) {
            $providers[] = $this->promotionsAdapter;
        }

        if ($this->vouchersAdapter instanceof DiscountProvider
            && ($forCompensation || config('checkout.integrations.vouchers.enabled', true))) {
            $providers[] = $this->vouchersAdapter;
        }

        return new DiscountCompositionService($providers);
    }

    public function getIdentifier(): string
    {
        return 'apply_discounts';
    }

    public function getName(): string
    {
        return 'Apply Discounts';
    }

    /** @return array<string> */
    public function getDependencies(): array
    {
        return ['calculate_pricing'];
    }

    public function canSkip(CheckoutSession $session): bool
    {
        $promotionsEnabled = config('checkout.integrations.promotions.enabled', true)
            && $this->promotionsAdapter !== null;
        $vouchersEnabled = config('checkout.integrations.vouchers.enabled', true)
            && $this->vouchersAdapter !== null;

        return ! $promotionsEnabled && ! $vouchersEnabled;
    }

    public function handle(CheckoutSession $session): StepResult
    {
        $composition = $this->compositionService();

        $discountData = $this->buildDiscountData($session);
        $result = $composition->evaluate($session, $discountData);

        $totalDiscount = $result['totalDiscount'];
        $allocations = $result['allocations'];

        $buffer = app(CheckoutDiscountCommitmentBuffer::class);
        $sessionId = (string) $session->getKey();
        $buffer->forget($sessionId);
        $commitments = $composition->commit($session, $allocations);
        $buffer->remember($sessionId, $commitments);

        $discountData['allocations'] = array_map(
            fn (DiscountProposal $p) => $p->toArray(),
            $allocations,
        );
        $discountData['commitments'] = array_map(
            static fn (DiscountCommitment $commitment): array => $commitment->toArray(),
            $commitments,
        );
        $discountData['total_discount'] = $totalDiscount;
        $discountData['applied_at'] = CarbonImmutable::now()->toIso8601String();

        CheckoutSessionStore::persistTotals($session, [
            'discount_data' => $discountData,
            'discount_total' => $totalDiscount,
        ]);
        if (! CompositeCartRevalidator::supports($session)) {
            $this->refreshCartSnapshot($session);
        }

        if ($session->getConnection()->transactionLevel() > 0) {
            $session->getConnection()->afterCommit(static fn () => $buffer->forget($sessionId));
        } else {
            $buffer->forget($sessionId);
        }

        return $this->success('Discounts applied', [
            'total_discount' => $totalDiscount,
            'allocations_count' => count($allocations),
        ]);
    }

    public function compensate(CheckoutSession $session): StepResult
    {
        $buffer = app(CheckoutDiscountCommitmentBuffer::class);
        $sessionId = (string) $session->getKey();
        $commitments = $buffer->get($sessionId) ?? $this->persistedCommitments($session);

        if ($commitments !== []) {
            $composition = $this->compositionService(forCompensation: true);
            $composition->release($session, $commitments);
            $buffer->forget($sessionId);
        }

        CheckoutSessionStore::persistTotals($session, [
            'discount_data' => [],
            'discount_total' => 0,
        ]);

        return $this->compensated('Discount commitments released', [
            'operation' => 'release_discount_commitments',
            'commitments_count' => count($commitments),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDiscountData(CheckoutSession $session): array
    {
        $existing = $session->discount_data ?? [];
        $snapshot = $session->cart_snapshot ?? [];

        return [
            'voucher_codes' => $existing['voucher_codes']
                ?? data_get($snapshot, 'metadata.voucher_codes', []),
        ];
    }

    private function refreshCartSnapshot(CheckoutSession $session): void
    {
        $cartManager = $this->cartManager;

        if ($cartManager === null) {
            if (! app()->bound(CartManagerInterface::class)) {
                return;
            }

            $resolvedCartManager = app(CartManagerInterface::class);

            if (! $resolvedCartManager instanceof CartManagerInterface) {
                return;
            }

            $cartManager = $resolvedCartManager;
        }

        $cart = $cartManager->getById($session->cart_id);

        if ($cart === null) {
            return;
        }

        $metadata = $cart->getAllMetadata();
        $conditions = $cart->getConditions()->toArray();
        $subtotal = $cart->subtotal()->getAmount();
        $total = $cart->total()->getAmount();

        CheckoutSessionStore::persist($session, [
            'cart_snapshot' => [
                'id' => $cart->getId(),
                'identifier' => $cart->getIdentifier(),
                'instance' => $cart->instance(),
                'version' => $cart->getVersion(),
                'items' => $cart->getItems()->toArray(),
                'metadata' => $metadata,
                'conditions' => $conditions,
                'totals' => [
                    'subtotal' => $subtotal,
                    'total' => $total,
                ],
                'subtotal' => $subtotal,
                'total' => $total,
                'item_count' => $cart->countItems(),
                'captured_at' => CarbonImmutable::now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * A redirect-based payment resumes in a new request. Rebuild commitments
     * from the session so provider reservations can still be released when a
     * later payment callback fails or the checkout is cancelled.
     *
     * @return array<string, DiscountCommitment>
     */
    private function persistedCommitments(CheckoutSession $session): array
    {
        $rawCommitments = data_get($session->discount_data ?? [], 'commitments', []);

        if (! is_array($rawCommitments)) {
            return [];
        }

        $commitments = [];

        foreach ($rawCommitments as $key => $rawCommitment) {
            if (! is_array($rawCommitment)) {
                continue;
            }

            $commitment = DiscountCommitment::fromArray($rawCommitment);

            if ($commitment->providerKey === '' || $commitment->candidateKey === '') {
                continue;
            }

            $commitments[is_string($key) ? $key : $commitment->providerKey . ':' . $commitment->candidateKey] = $commitment;
        }

        return $commitments;
    }
}

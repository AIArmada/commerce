<?php

declare(strict_types=1);

use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Checkout\Actions\CheckoutFinalizer;
use AIArmada\Checkout\Contracts\PaymentCompensationInterface;
use AIArmada\Checkout\Data\PaymentRequest;
use AIArmada\Checkout\Data\PaymentResult;
use AIArmada\Checkout\Data\PaymentStatus;
use AIArmada\Checkout\Data\StepResult;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\CheckoutStepInterface;
use AIArmada\Checkout\Runtime\PaymentProcessorInterface;
use AIArmada\Checkout\Services\CheckoutService;
use AIArmada\Checkout\Services\CheckoutStepRegistry;
use AIArmada\Checkout\Services\PaymentGatewayResolver;
use AIArmada\Checkout\Services\StepExecutor;
use AIArmada\Checkout\States\PaymentFailed;
use AIArmada\Checkout\States\Processing;
use AIArmada\Checkout\Steps\CreateOrderStep;
use AIArmada\Checkout\Steps\DispatchDocumentGenerationStep;
use AIArmada\Checkout\Steps\ProcessPaymentStep;
use AIArmada\Orders\Contracts\OrderFulfillment;
use AIArmada\Orders\Models\Order;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('rolls back the order and refunds the payment when a post-order step fails', function (): void {
    config([
        'checkout.owner.enabled' => false,
        'checkout.documents.generate_invoice' => true,
        'checkout.documents.generate_receipt' => false,
        'orders.owner.enabled' => false,
        'docs.owner.enabled' => false,
    ]);
    Bus::fake();

    $cartManager = mock(CartManagerInterface::class);
    $cartManager->shouldReceive('getById')->andReturnNull();
    app()->instance(CartManagerInterface::class, $cartManager);

    $tracker = new class
    {
        public int $refunds = 0;

        /** @var list<int> */
        public array $refundLevels = [];
    };

    $processor = new class($tracker) implements PaymentCompensationInterface, PaymentProcessorInterface
    {
        public function __construct(private readonly object $tracker) {}

        public function getIdentifier(): string
        {
            return 'test';
        }

        public function getName(): string
        {
            return 'Test';
        }

        public function isAvailable(CheckoutSession $session): bool
        {
            return true;
        }

        public function createPayment(CheckoutSession $session, PaymentRequest $request): PaymentResult
        {
            return new PaymentResult(
                status: PaymentStatus::Completed,
                paymentId: 'pay_post_order_failure',
                transactionId: 'txn_post_order_failure',
                amount: 1000,
                currency: 'MYR',
                provider: 'test',
            );
        }

        public function handleCallback(array $payload): PaymentResult
        {
            return PaymentResult::failed('unused');
        }

        public function getRedirectUrl(CheckoutSession $session): ?string
        {
            return null;
        }

        public function refund(string $paymentId, int $amount, ?string $reason = null): PaymentResult
        {
            $this->tracker->refunds++;
            $this->tracker->refundLevels[] = DB::transactionLevel();

            return new PaymentResult(status: PaymentStatus::Refunded, paymentId: $paymentId, amount: $amount);
        }

        public function checkStatus(string $paymentId): PaymentResult
        {
            return PaymentResult::processing($paymentId);
        }

        public function voidPayment(string $paymentId, ?string $reason = null): PaymentResult
        {
            return new PaymentResult(status: PaymentStatus::Cancelled, paymentId: $paymentId);
        }
    };

    $resolver = new PaymentGatewayResolver(defaultGateway: 'test');
    $resolver->register('test', $processor);

    $failingStep = new class implements CheckoutStepInterface
    {
        public function getIdentifier(): string
        {
            return 'commit_scoped_capacity';
        }

        public function getName(): string
        {
            return 'Confirm Scoped Capacity';
        }

        /** @return list<string> */
        public function getDependencies(): array
        {
            return ['create_order'];
        }

        public function validate(CheckoutSession $session): array
        {
            return [];
        }

        public function handle(CheckoutSession $session): StepResult
        {
            return StepResult::failed('commit_scoped_capacity', 'Scoped capacity confirmation failed', [
                'capacity' => 'boom',
            ]);
        }

        public function canSkip(CheckoutSession $session): bool
        {
            return false;
        }

        public function compensate(CheckoutSession $session): StepResult
        {
            return StepResult::compensated('commit_scoped_capacity');
        }
    };

    $passingStep = new class implements CheckoutStepInterface
    {
        public function getIdentifier(): string
        {
            return 'calculate_shipping';
        }

        public function getName(): string
        {
            return 'Calculate Shipping';
        }

        /** @return list<string> */
        public function getDependencies(): array
        {
            return [];
        }

        public function validate(CheckoutSession $session): array
        {
            return [];
        }

        public function handle(CheckoutSession $session): StepResult
        {
            return StepResult::success('calculate_shipping');
        }

        public function canSkip(CheckoutSession $session): bool
        {
            return false;
        }

        public function compensate(CheckoutSession $session): StepResult
        {
            return StepResult::compensated('calculate_shipping');
        }
    };

    $persistStep = new class implements CheckoutStepInterface
    {
        public function getIdentifier(): string
        {
            return 'persist_customer';
        }

        public function getName(): string
        {
            return 'Persist Customer';
        }

        /** @return list<string> */
        public function getDependencies(): array
        {
            return [];
        }

        public function validate(CheckoutSession $session): array
        {
            return [];
        }

        public function handle(CheckoutSession $session): StepResult
        {
            return StepResult::success('persist_customer');
        }

        public function canSkip(CheckoutSession $session): bool
        {
            return false;
        }

        public function compensate(CheckoutSession $session): StepResult
        {
            return StepResult::compensated('persist_customer');
        }
    };

    $registry = new CheckoutStepRegistry;
    $registry->register('calculate_shipping', $passingStep);
    $registry->register('process_payment', new ProcessPaymentStep($resolver));
    $registry->register('persist_customer', $persistStep);
    $registry->register('create_order', new CreateOrderStep);
    $registry->register('dispatch_documents', new DispatchDocumentGenerationStep);
    $registry->register('commit_scoped_capacity', $failingStep);
    $registry->setOrder(['calculate_shipping', 'process_payment', 'persist_customer', 'create_order', 'dispatch_documents', 'commit_scoped_capacity']);

    $service = new CheckoutService(
        stepRegistry: $registry,
        events: app(Dispatcher::class),
        stepExecutor: new StepExecutor($registry, app(Dispatcher::class)),
        finalizer: new CheckoutFinalizer(app(Dispatcher::class)),
        paymentResolver: $resolver,
    );

    $baselineTransactionLevel = DB::transactionLevel();
    $session = CheckoutSession::forceCreate([
        'cart_id' => 'post-order-failure-cart',
        'status' => Processing::class,
        'selected_payment_gateway' => 'test',
        'currency' => 'MYR',
        'subtotal' => 1000,
        'grand_total' => 1000,
        'cart_snapshot' => ['items' => [[
            'id' => (string) Str::uuid(),
            'name' => 'Test Item',
            'quantity' => 1,
            'price' => 1000,
            'currency' => 'MYR',
        ]]],
        'step_states' => [
            'calculate_shipping' => 'pending',
            'process_payment' => 'pending',
            'persist_customer' => 'pending',
            'create_order' => 'pending',
            'dispatch_documents' => 'pending',
            'commit_scoped_capacity' => 'pending',
        ],
    ]);

    $result = $service->processCheckout($session);
    $fresh = $session->fresh();

    expect($result->success)->toBeFalse()
        ->and($result->message)->toBe('Scoped capacity confirmation failed')
        ->and($result->errors)->toHaveKey('capacity')
        ->and($result->errors)->not->toHaveKey('interrupted')
        ->and($fresh->status)->toBeInstanceOf(PaymentFailed::class)
        ->and($fresh->order_id)->toBeNull()
        ->and(Order::query()->count())->toBe(0)
        ->and($tracker->refunds)->toBe(1)
        ->and($tracker->refundLevels)->toBe([$baselineTransactionLevel])
        ->and($session->fresh()->getCompensationLog())->not->toBe([]);
});

it('compensates an existing order by canceling it', function (): void {
    $order = Order::query()->create([
        'order_number' => 'ORD-COMPENSATE-' . uniqid(),
        'subtotal' => 1000,
        'grand_total' => 1000,
        'currency' => 'MYR',
    ]);
    $fulfillment = mock(OrderFulfillment::class);
    $fulfillment->shouldReceive('cancel')->once()->with((string) $order->getKey(), 'Checkout compensation', 'checkout');
    app()->instance(OrderFulfillment::class, $fulfillment);

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'order-compensate-session',
        'order_id' => $order->getKey(),
    ]);

    $result = (new CreateOrderStep)->compensate($session);

    expect($result->isCompensated())->toBeTrue()
        ->and($result->data['operation'])->toBe('order_compensation');
});

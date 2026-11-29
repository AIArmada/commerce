<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Support\PostgresOrderLockWorker;
use AIArmada\Commerce\Tests\Support\PostgresOrderSplitEnvironment;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderCanceled;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\States\Processing;
use AIArmada\Ticketing\Contracts\PassIssuerInterface;
use AIArmada\Ticketing\Data\PassIssuanceContext;
use AIArmada\Ticketing\Events\PassIssued;
use AIArmada\Ticketing\Events\PassRevoked;
use AIArmada\Ticketing\Features\Passes\EntryPoints\Listeners\IssuePassesOnFulfillment;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Persistence\PassIssuer;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventFacade;

beforeEach(function (): void {
    if (! PostgresOrderSplitEnvironment::skipUnlessEnabled()) {
        $this->markTestSkipped('Set PR43_POSTGRES_CONCURRENCY=true with PostgreSQL DB_* settings.');
    }
});

function splitPassEnvironment(string $suffix): PostgresOrderSplitEnvironment
{
    return PostgresOrderSplitEnvironment::boot($suffix, [
        dirname(__DIR__, 3) . '/packages/events/database/migrations',
        dirname(__DIR__, 3) . '/packages/ticketing/database/migrations',
        dirname(__DIR__, 3) . '/packages/seating/database/migrations',
    ]);
}

function splitPassOrder(int $quantity = 2): Order
{
    $ticketType = TicketType::factory()->forHost(Event::factory()->create())->create([
        'status' => 'active',
        'visibility' => 'public',
    ]);

    $order = Order::create([
        'order_number' => 'ORD-SPLIT-PASS-' . mb_strtoupper(fake()->bothify('??####')),
        'status' => Processing::class,
        'currency' => 'USD',
        'subtotal' => 10000,
        'grand_total' => 10000,
    ]);

    OrderItem::create([
        'order_id' => $order->getKey(),
        'purchasable_type' => TicketType::class,
        'purchasable_id' => $ticketType->getKey(),
        'name' => 'Split Ticket',
        'quantity' => $quantity,
        'unit_price' => 5000,
        'total' => 5000 * $quantity,
    ]);

    return $order->fresh();
}

function splitPassReadyDirectory(): string
{
    $directory = sys_get_temp_dir() . '/pr43-order-lock-' . getmypid() . '-' . bin2hex(random_bytes(4));

    if (! is_dir($directory)) {
        mkdir($directory, 0777, true);
    }

    return $directory;
}

function splitPassWaitForFile(string $path, float $seconds = 15.0): void
{
    $deadline = microtime(true) + $seconds;

    while (! is_file($path) && microtime(true) < $deadline) {
        usleep(10000);
    }

    if (! is_file($path)) {
        throw new RuntimeException('Timed out waiting for the PostgreSQL lock worker.');
    }
}

it('serializes fulfillment against a cross-process order update and revokes passes on cancel', function (): void {
    $environment = splitPassEnvironment('ticketing_lock');

    try {
        $orderConnection = DB::connection($environment->orderConnectionName());
        $order = splitPassOrder();
        $directory = splitPassReadyDirectory();
        $readyFile = $directory . '/ready';
        $doneFile = $directory . '/done';
        $worker = PostgresOrderLockWorker::start(
            $environment->workerArguments(),
            (string) $order->getKey(),
            $readyFile,
            $doneFile,
        );

        $worker->start();

        $barrierHit = false;
        $revokedLevels = [];

        EventFacade::listen(PassRevoked::class, function () use ($orderConnection, &$revokedLevels): void {
            $revokedLevels[] = $orderConnection->transactionLevel();
        });

        $orderConnection->listen(function ($query) use ($readyFile, $doneFile, &$barrierHit): void {
            if ($barrierHit || ! str_contains($query->sql, 'for update') || ! str_contains($query->sql, 'orders')) {
                return;
            }

            $barrierHit = true;
            file_put_contents($readyFile, 'ready');
            splitPassWaitForFile($doneFile);
        });

        $listener = app(IssuePassesOnFulfillment::class);
        $event = new OrderFulfillmentRequired($order, 'txn-split-lock', 'stripe');

        $listener->handle($event);

        $workerResult = PostgresOrderLockWorker::await($worker, $doneFile);

        expect($barrierHit)->toBeTrue()
            ->and($workerResult['ok'])->toBeFalse()
            ->and($workerResult['sqlstate'])->toBe('55P03')
            ->and(Pass::query()->withoutOwnerScope()->count())->toBe(2);

        (new OrderCanceled($order->fresh(), 'Customer request'))->handle();

        expect(Pass::query()->withoutOwnerScope()->where('status', 'revoked')->count())->toBe(2)
            ->and($revokedLevels)->toBe([0, 0]);

        $listener->handle($event);

        expect(Pass::query()->withoutOwnerScope()->count())->toBe(2);
    } finally {
        $environment->tearDown();
    }
});

it('rolls back split fulfillment on failure and replays idempotently after the order lock releases', function (): void {
    $environment = splitPassEnvironment('ticketing_rollback');

    try {
        $orderConnection = DB::connection($environment->orderConnectionName());
        $order = splitPassOrder();
        $realIssuer = app(PassIssuer::class);
        $passLevels = [];

        EventFacade::listen(PassIssued::class, function () use ($orderConnection, &$passLevels): void {
            $passLevels[] = $orderConnection->transactionLevel();
        });

        app()->instance(PassIssuerInterface::class, new class($realIssuer) implements PassIssuerInterface
        {
            public function __construct(private readonly PassIssuer $issuer) {}

            public function issuePassesFor(PassIssuanceContext $context): array
            {
                $this->issuer->issuePassesFor($context);

                throw new RuntimeException('Simulated child write failure.');
            }
        });

        try {
            expect(fn (): mixed => app(IssuePassesOnFulfillment::class)->handle(
                new OrderFulfillmentRequired($order, 'txn-split-rollback', 'stripe')
            ))->toThrow(RuntimeException::class, 'Simulated child write failure.');
        } finally {
            app()->instance(PassIssuerInterface::class, $realIssuer);
        }

        expect(Pass::query()->withoutOwnerScope()->count())->toBe(0)
            ->and($orderConnection->transactionLevel())->toBe(0);

        $listener = app(IssuePassesOnFulfillment::class);
        $event = new OrderFulfillmentRequired($order, 'txn-split-replay', 'stripe');

        $listener->handle($event);
        $listener->handle($event);

        expect(Pass::query()->withoutOwnerScope()->count())->toBe(2)
            ->and($passLevels)->toBe([0, 0]);
    } finally {
        $environment->tearDown();
    }
});

<?php

declare(strict_types=1);

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\CashierChipServiceProvider;
use AIArmada\CashierChip\Events\PaymentFailed;
use AIArmada\CashierChip\Events\PaymentSucceeded;
use AIArmada\CashierChip\Events\SubscriptionRenewed;
use AIArmada\CashierChip\Features\Subscriptions\Actions\SyncChipPurchaseStatus;
use AIArmada\Chip\ChipServiceProvider;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Commerce\Tests\CashierChip\Fixtures\User;
use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Session\SessionServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\Permission\PermissionServiceProvider;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

require dirname(__DIR__, 4) . '/vendor/autoload.php';

[, $schema, $workDir, $role, $userId, $subscriptionId, $purchaseId] = $argv;

if (
    preg_match('/^cashier_chip_race_[a-f0-9]{16}$/D', $schema) !== 1
    || ! is_dir($workDir)
    || ! in_array($role, ['paid', 'failed'], true)
    || $purchaseId === ''
) {
    throw new InvalidArgumentException('Invalid Cashier CHIP race worker arguments.');
}

$worker = new class('worker') extends Orchestra
{
    private string $schema;

    public function bootForWorker(string $schema): void
    {
        $this->schema = $schema;
        $this->setUp();
    }

    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            EventServiceProvider::class,
            SessionServiceProvider::class,
            CacheServiceProvider::class,
            DatabaseServiceProvider::class,
            PermissionServiceProvider::class,
            ChipServiceProvider::class,
            CashierChipServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('app.env', 'testing');
        $app['config']->set('app.timezone', 'UTC');
        $app['config']->set('database.default', 'cashier_chip_race');
        $app['config']->set('database.connections.cashier_chip_race', [
            ...PostgresTestDatabase::configuration(),
            'search_path' => $this->schema,
        ]);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('cache.stores.array', [
            'driver' => 'array',
            'serialize' => false,
        ]);
        $app['config']->set('session.driver', 'array');
        $app['config']->set('chip.collect.api_key', 'test_secret_key');
        $app['config']->set('chip.collect.brand_id', 'test_brand_id');
        $app['config']->set('chip.environment', 'sandbox');
        $app['config']->set('chip.webhooks.verify_signature', false);
        $app['config']->set('cashier-chip.currency', 'MYR');
        $app['config']->set('cashier-chip.currency_locale', 'ms_MY');
        $app['config']->set('cashier-chip.webhooks.secret', 'test_webhook_secret');
        $app['config']->set('cashier-chip.owner.enabled', false);
        $app['config']->set('cashier-chip.owner.include_global', false);
        $app['config']->set('cashier-chip.owner.auto_assign_on_create', true);
        $app['config']->set('cashier-chip.owner.validate_billable_owner', false);
    }
};

$worker->bootForWorker($schema);

Cashier::useCustomerModel(User::class);
Cashier::fake();

$connection = DB::connection('cashier_chip_race');
$pid = (int) $connection->selectOne('select pg_backend_pid() as pid')->pid;
file_put_contents($workDir . '/' . $role . '.pid', (string) $pid);
file_put_contents($workDir . '/' . $role . '.ready', '1');

$events = [];

try {
    $deadline = microtime(true) + 30;

    while (! is_file($workDir . '/start-' . $role)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for the race start signal.');
        }

        usleep(10000);
    }

    foreach ([PaymentSucceeded::class, PaymentFailed::class, SubscriptionRenewed::class] as $eventClass) {
        Event::listen($eventClass, static function () use (&$events, $eventClass): void {
            $events[] = class_basename($eventClass);
        });
    }

    $user = User::query()->findOrFail($userId);
    $purchase = [
        'id' => $purchaseId,
        'client_id' => 'cli_race',
        'status' => $role === 'paid' ? 'paid' : 'error',
        'purchase' => [
            'total' => 1000,
            'currency' => 'MYR',
            'metadata' => [
                'subscription_type' => 'default',
                'subscription_id' => $subscriptionId,
            ],
        ],
    ];
    $purchaseData = PurchaseData::from($purchase);

    if ($role === 'paid') {
        $paused = false;

        $connection->beforeExecuting(static function (string $query, array $bindings) use (&$paused, $purchaseId, $workDir, $pid): void {
            if (
                $paused
                || ! str_starts_with(mb_strtolower($query), 'insert into')
                || ! str_contains($query, 'cashier_chip_processed_purchases')
                || ! in_array($purchaseId, $bindings, true)
            ) {
                return;
            }

            $paused = true;
            file_put_contents($workDir . '/paid-holding', (string) $pid);

            $deadline = microtime(true) + 30;

            while (! is_file($workDir . '/release')) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Timed out waiting for the paid worker release signal.');
                }

                usleep(10000);
            }
        });

        SyncChipPurchaseStatus::run($user, $purchaseData, $purchase);
    } else {
        SyncChipPurchaseStatus::make()->syncFailed($user, $purchaseData, $purchase);
    }

    $result = ['ok' => true, 'events' => $events];
} catch (Throwable $exception) {
    $result = [
        'ok' => false,
        'error' => $exception::class . ': ' . $exception->getMessage(),
        'events' => $events,
    ];
}

file_put_contents($workDir . '/result-' . $role . '.json', json_encode($result, JSON_THROW_ON_ERROR));

exit(($result['ok'] ?? false) ? 0 : 1);

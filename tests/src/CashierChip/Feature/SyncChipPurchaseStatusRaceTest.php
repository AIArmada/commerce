<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;
use AIArmada\Commerce\Tests\CashierChip\Fixtures\User;
use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses(CashierChipTestCase::class);

function cashierChipRaceWaitForFile(string $path, Process $process, string $label): void
{
    $deadline = microtime(true) + 60;

    while (! is_file($path)) {
        if (! $process->isRunning()) {
            $process->wait();

            throw new RuntimeException('Cashier CHIP race worker exited before ' . $label . ': ' . $process->getOutput() . $process->getErrorOutput());
        }

        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for Cashier CHIP race worker to reach ' . $label . '.');
        }

        usleep(10000);
    }
}

/**
 * @return array<string, mixed>
 */
function cashierChipRaceResult(string $path, Process $process): array
{
    $process->wait();

    if (! is_file($path)) {
        throw new RuntimeException('Cashier CHIP race worker did not write a result: ' . $process->getOutput() . $process->getErrorOutput());
    }

    $decoded = json_decode((string) file_get_contents($path), true);

    if (! is_array($decoded)) {
        throw new RuntimeException('Cashier CHIP race worker result was not JSON.');
    }

    return $decoded;
}

it('serializes concurrent paid and failed deliveries so failure cannot overwrite a settled payment', function (): void {
    $schema = 'cashier_chip_race_' . bin2hex(random_bytes(8));
    $connectionName = 'cashier_chip_race';
    $workDir = sys_get_temp_dir() . '/cashier-chip-race-' . bin2hex(random_bytes(8));

    config()->set('commerce-support.database.morph_key_type', 'uuid');
    config()->set("database.connections.{$connectionName}", [
        ...PostgresTestDatabase::configuration(),
        'search_path' => $schema,
    ]);
    DB::purge($connectionName);
    $connection = DB::connection($connectionName);
    $connection->statement(sprintf('CREATE SCHEMA "%s"', $schema));
    mkdir($workDir);

    $paid = null;
    $failed = null;
    $workerEnv = [
        'DB_CONNECTION' => 'pgsql',
        'DB_HOST' => (string) env('DB_HOST', '127.0.0.1'),
        'DB_PORT' => (string) env('DB_PORT', '5432'),
        'DB_DATABASE' => (string) env('DB_DATABASE', 'commerce_test'),
        'DB_USERNAME' => (string) env('DB_USERNAME', 'postgres'),
        'DB_PASSWORD' => (string) env('DB_PASSWORD', ''),
    ];

    try {
        expect(Artisan::call('migrate', [
            '--database' => $connectionName,
            '--path' => dirname(__DIR__, 4) . '/packages/cashier-chip/database/migrations',
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0);

        $connection->getSchemaBuilder()->create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamps();
        });

        $now = CarbonImmutable::now();
        $userId = (string) Str::uuid();
        $subscriptionId = (string) Str::uuid();
        $itemId = (string) Str::uuid();
        $purchaseId = 'pur_race_' . Str::lower(Str::random(12));

        $connection->table('users')->insert([
            'id' => $userId,
            'name' => 'Race User',
            'email' => 'race-' . $purchaseId . '@example.com',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $connection->table('cashier_chip_subscriptions')->insert([
            'id' => $subscriptionId,
            'owner_type' => null,
            'owner_id' => null,
            'billable_type' => (new User)->getMorphClass(),
            'billable_id' => $userId,
            'type' => 'default',
            'chip_id' => 'sub_' . $purchaseId,
            'chip_status' => 'active',
            'chip_price' => 'price_race',
            'quantity' => 1,
            'recurring_token' => null,
            'billing_interval' => 'month',
            'billing_interval_count' => 1,
            'trial_ends_at' => null,
            'next_billing_at' => $now->subDay(),
            'ends_at' => null,
            'canceled_at' => null,
            'paused_at' => null,
            'past_due_at' => null,
            'trial_started_at' => null,
            'renewed_at' => null,
            'coupon_id' => null,
            'coupon_discount' => null,
            'coupon_duration' => null,
            'coupon_applied_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $connection->table('cashier_chip_subscription_items')->insert([
            'id' => $itemId,
            'owner_type' => null,
            'owner_id' => null,
            'subscription_id' => $subscriptionId,
            'chip_id' => 'item_' . $purchaseId,
            'chip_product' => 'prod_race',
            'chip_price' => 'price_race',
            'quantity' => 1,
            'unit_amount' => 1000,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $makeWorker = static fn (string $role): Process => new Process([
            PHP_BINARY,
            __DIR__ . '/SyncChipPurchaseStatusRaceWorker.php',
            $schema,
            $workDir,
            $role,
            $userId,
            $subscriptionId,
            $purchaseId,
        ], env: $workerEnv, timeout: 90);

        $paid = $makeWorker('paid');
        $failed = $makeWorker('failed');
        $paid->start();
        $failed->start();

        cashierChipRaceWaitForFile($workDir . '/paid.pid', $paid, 'boot');
        cashierChipRaceWaitForFile($workDir . '/failed.pid', $failed, 'boot');

        file_put_contents($workDir . '/start-paid', '1');
        cashierChipRaceWaitForFile($workDir . '/paid-holding', $paid, 'holding before success marker');
        $paidPid = (int) file_get_contents($workDir . '/paid-holding');

        file_put_contents($workDir . '/start-failed', '1');

        $deadline = microtime(true) + 30;
        $failedPid = (int) file_get_contents($workDir . '/failed.pid');

        while (true) {
            if (is_file($workDir . '/result-failed.json')) {
                throw new RuntimeException('Failed worker exited before blocking: ' . (string) file_get_contents($workDir . '/result-failed.json'));
            }

            $blocked = (bool) $connection->scalar(
                'select cast(? as integer) = any(pg_blocking_pids(cast(? as integer)))',
                [$paidPid, $failedPid],
            );

            if ($blocked) {
                break;
            }

            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Failed worker never blocked behind the paid delivery.');
            }

            usleep(10000);
        }

        file_put_contents($workDir . '/release', '1');

        $paidResult = cashierChipRaceResult($workDir . '/result-paid.json', $paid);
        $failedResult = cashierChipRaceResult($workDir . '/result-failed.json', $failed);

        foreach (['paid' => $paidResult, 'failed' => $failedResult] as $role => $result) {
            if (($result['ok'] ?? false) !== true) {
                throw new RuntimeException($role . ' worker failed: ' . json_encode($result));
            }
        }

        expect($paidResult['events'] ?? [])
            ->toContain('PaymentSucceeded')
            ->and($paidResult['events'] ?? [])->toContain('SubscriptionRenewed')
            ->and($failedResult['events'] ?? [])->toBe([]);

        $fresh = $connection->table('cashier_chip_subscriptions')->where('id', $subscriptionId)->first();

        expect($fresh)->not->toBeNull()
            ->and($fresh->chip_status)->toBe('active')
            ->and($fresh->past_due_at)->toBeNull()
            ->and($fresh->renewed_at)->not->toBeNull()
            ->and(CarbonImmutable::parse((string) $fresh->next_billing_at)->isFuture())->toBeTrue();

        $markers = $connection->table('cashier_chip_processed_purchases')
            ->where('purchase_id', $purchaseId)
            ->orderBy('event')
            ->pluck('event')
            ->all();

        expect($markers)->toBe(['payment_succeeded'])
            ->and($connection->table('cashier_chip_renewal_attempts')
                ->where('subscription_id', $subscriptionId)
                ->where('status', 'completed')
                ->where('purchase_id', $purchaseId)
                ->count())->toBe(1);
    } finally {
        foreach ([$paid, $failed] as $process) {
            if ($process instanceof Process && $process->isRunning()) {
                $process->stop(0);
            }
        }

        $connection->statement(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $schema));
        DB::purge($connectionName);

        foreach (glob($workDir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        if (is_dir($workDir)) {
            @rmdir($workDir);
        }
    }
});

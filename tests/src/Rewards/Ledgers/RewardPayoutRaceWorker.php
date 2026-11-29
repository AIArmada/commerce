<?php

declare(strict_types=1);

// Race worker for payout cancel/confirm. Executed only as a standalone OS
// process; returns immediately when merely included.

use AIArmada\Rewards\Features\Finance\Actions\CancelRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\ConfirmRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\RequestRewardPayoutAction;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerWorkerDb;
use AIArmada\Rewards\Tests\Support\RewardRaceWorkerBoot;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$options = getopt('', ['database:', 'mode:', 'ready-dir:', 'slot:']);

$fail = static function (string $message): never {
    echo json_encode(['ok' => false, 'error' => $message], JSON_THROW_ON_ERROR) . "\n";

    exit(1);
};

$database = (string) ($options['database'] ?? '');
$mode = (string) ($options['mode'] ?? '');
$readyDir = (string) ($options['ready-dir'] ?? '');
$slot = (int) ($options['slot'] ?? -1);

if (preg_match('/^share_rewards_test_rewards_ledger_[a-z0-9_]{1,30}$/', $database) !== 1) {
    $fail('Refusing a database outside the isolated rewards-ledger namespace.');
}

if (! in_array($mode, ['payout-cancel', 'payout-confirm', 'payout-request'], true) || $readyDir === '' || ! in_array($slot, [0, 1], true)) {
    $fail('Missing race job arguments.');
}

$payloadFile = $readyDir . '/payload.json';

if (! is_file($payloadFile)) {
    $fail('Missing race payload.');
}

$payload = json_decode((string) file_get_contents($payloadFile), true);

if (! is_array($payload)) {
    $fail('Race payload must be JSON.');
}

$basePath = realpath(__DIR__ . '/../../../../');

if (! is_string($basePath) || ! is_file($basePath . '/vendor/autoload.php')) {
    $fail('Unable to locate the monorepo base path.');
}

require $basePath . '/vendor/autoload.php';

(new RewardRaceWorkerBoot('worker'))->bootForWorker();

$workerConfig = RewardLedgerWorkerDb::connectionConfig($database);

config(['database.connections.rewards_payout_race' => $workerConfig]);
DB::purge('rewards_payout_race');
DB::setDefaultConnection('rewards_payout_race');

file_put_contents($readyDir . '/ready-' . $slot, (string) $slot);

$deadline = microtime(true) + 25.0;

while ((! is_file($readyDir . '/ready-0') || ! is_file($readyDir . '/ready-1')) && microtime(true) < $deadline) {
    usleep(20000);
}

if (! is_file($readyDir . '/ready-0') || ! is_file($readyDir . '/ready-1')) {
    $fail('Race barrier timed out.');
}

usleep(50000 * $slot);

try {
    $requestId = (string) ($payload['request_id'] ?? '');
    $actorId = (string) ($payload['actor_id'] ?? '');

    if ($mode === 'payout-cancel') {
        $result = CancelRewardPayoutAction::run($requestId, 'user', $actorId, 'staff', 'race-cancel');
    } elseif ($mode === 'payout-request') {
        $result = RequestRewardPayoutAction::run(
            (string) $payload['award_id'],
            (string) $payload['payee_id'],
            'manual',
            'program',
            'user',
            (string) $payload['staff_id'],
            'staff',
        );
    } else {
        $result = ConfirmRewardPayoutAction::run(
            $requestId,
            ['bank_reference' => 'race-bank'],
            'user',
            $actorId,
            'staff',
        );
    }

    echo json_encode([
        'ok' => true,
        'status' => $result->status->value,
        'request_id' => (string) $result->getKey(),
    ], JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $exception) {
    echo json_encode([
        'ok' => false,
        'error' => $exception::class . ': ' . $exception->getMessage(),
    ], JSON_THROW_ON_ERROR) . "\n";
}

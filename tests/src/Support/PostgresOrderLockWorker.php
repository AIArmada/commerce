<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

final class PostgresOrderLockWorker
{
    /**
     * @param  array{0: string, 1: string, 2: string}  $connection
     */
    public static function start(array $connection, string $orderId, string $readyFile, string $doneFile, string $lockTimeout = '1s'): Process
    {
        $script = <<<'PHP'
$dsn = $argv[1];
$user = $argv[2];
$password = $argv[3];
$orderId = $argv[4];
$readyFile = $argv[5];
$doneFile = $argv[6];
$lockTimeout = $argv[7];

$result = ['ok' => false, 'sqlstate' => null, 'message' => 'worker did not start'];

try {
    $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $deadline = microtime(true) + 15.0;

    while (! is_file($readyFile) && microtime(true) < $deadline) {
        usleep(10000);
    }

    if (! is_file($readyFile)) {
        $result = ['ok' => false, 'sqlstate' => null, 'message' => 'ready barrier timed out'];
    } else {
        $pdo->exec("SET lock_timeout = '" . str_replace("'", '', $lockTimeout) . "'");
        $statement = $pdo->prepare('UPDATE orders SET status = ?, canceled_at = now() WHERE id = ?');
        $statement->execute(['canceled', $orderId]);
        $result = ['ok' => true, 'sqlstate' => null, 'message' => 'updated'];
    }
} catch (Throwable $exception) {
    $result = [
        'ok' => false,
        'sqlstate' => $exception instanceof PDOException ? ($exception->errorInfo[0] ?? null) : null,
        'message' => $exception->getMessage(),
    ];
}

file_put_contents($doneFile, json_encode($result, JSON_THROW_ON_ERROR));
PHP;

        return new Process([
            PHP_BINARY,
            '-r',
            $script,
            $connection[0],
            $connection[1],
            $connection[2],
            $orderId,
            $readyFile,
            $doneFile,
            $lockTimeout,
        ], timeout: 30);
    }

    public static function await(Process $process, string $doneFile): array
    {
        $process->wait();

        $deadline = microtime(true) + 10.0;

        while (! is_file($doneFile) && microtime(true) < $deadline) {
            usleep(10000);
        }

        if (! is_file($doneFile)) {
            throw new RuntimeException('Order lock worker did not report a result: ' . $process->getErrorOutput());
        }

        $result = json_decode((string) file_get_contents($doneFile), true);

        if (! is_array($result)) {
            throw new RuntimeException('Order lock worker returned malformed output.');
        }

        return $result;
    }
}

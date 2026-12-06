<?php

declare(strict_types=1);

function migrationPolicyPath(string $path): bool
{
    return preg_match('~^(?:packages/[^/]+/(?:database/migrations|src/(?:Features/[^/]+/)?Database/Migrations)|(?:demo|tests)/database/migrations)/.+\.php(?:\.stub)?$~D', $path) === 1;
}

function runtimePolicyPath(string $path): bool
{
    return preg_match('~^packages/[^/]+/src/.+\.php$~D', $path) === 1;
}

function runtimePolicyViolations(string $source): array
{
    $violations = [];

    foreach (token_get_all($source) as $token) {
        if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }

        $parts = explode('\\', $token[1]);
        if (strtolower((string) end($parts)) === 'softdeletes') {
            $violations[] = ['line' => $token[2], 'rule' => 'runtime.soft-delete', 'message' => 'Do not reference the Eloquent SoftDeletes trait in package source.'];
        }
    }

    return $violations;
}

function literalMigrationSql(array $tokens, int $index): ?string
{
    $token = $tokens[$index];
    if (! is_array($token)) {
        return null;
    }

    if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
        $literal = $token[1];
        $value = substr($literal, 1, -1);

        return $literal[0] === "'"
            ? str_replace(["\\\\", "\\'"], ["\\", "'"], $value)
            : stripcslashes($value);
    }

    if ($token[0] === T_ENCAPSED_AND_WHITESPACE
        && is_array($tokens[$index - 1] ?? null)
        && $tokens[$index - 1][0] === T_START_HEREDOC
        && is_array($tokens[$index + 1] ?? null)
        && $tokens[$index + 1][0] === T_END_HEREDOC) {
        return $token[1];
    }

    return null;
}

function literalSqlDefinesForeignKey(string $sql): bool
{
    $sql = preg_replace_callback(
        '~\x27(?:\x27\x27|[^\x27])*\x27|"(?:\"\"|[^"])*"|--[^\r\n]*|/\*.*?\*/~s',
        static fn (array $match): string => $match[0][0] === '"' ? ' identifier ' : ' ',
        $sql,
    );

    if ($sql === null || preg_match('~^\s*(?:create\s+(?:(?:unlogged|temporary|temp)\s+)?table|alter\s+table)\b~i', $sql) !== 1) {
        return false;
    }

    return preg_match('~\bforeign\s+key\s*\(|\breferences\s+[a-z_][a-z0-9_$]*~i', $sql) === 1;
}

function migrationPolicyViolations(string $path, string $source): array
{
    $tokens = array_values(array_filter(
        token_get_all($source),
        static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
    ));
    $package = str_starts_with($path, 'packages/');
    $foreignMethods = ['foreign', 'constrained', 'cascadeondelete', 'cascadeonupdate', 'restrictondelete', 'restrictonupdate', 'nullondelete', 'nullonupdate', 'noactionondelete', 'noactiononupdate'];
    $softDeleteMethods = ['softdeletes', 'softdeletestz'];
    $columnMethods = ['timestamp', 'timestamptz', 'datetime', 'datetimetz', 'date', 'string', 'boolean', 'integer', 'biginteger', 'uuid', 'json', 'jsonb'];
    $violations = [];

    if ($package) {
        foreach ($tokens as $index => $token) {
            $sql = literalMigrationSql($tokens, $index);
            if ($sql !== null && literalSqlDefinesForeignKey($sql)) {
                $violations[] = ['line' => $token[2], 'rule' => 'migration.foreign-key', 'message' => 'Do not define database foreign keys in literal migration SQL.'];
            }
        }
    }

    for ($i = 0, $count = count($tokens); $i + 2 < $count; $i++) {
        $operator = $tokens[$i];
        $method = $tokens[$i + 1];

        if (! is_array($operator)
            || ! in_array($operator[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            || ! is_array($method)
            || $method[0] !== T_STRING
            || $tokens[$i + 2] !== '(') {
            continue;
        }

        $name = strtolower($method[1]);
        $line = $method[2];

        if ($name === 'json') {
            $violations[] = ['line' => $line, 'rule' => 'migration.jsonb', 'message' => 'Use jsonb() instead of json() in migrations.'];
        }

        if (! $package) {
            continue;
        }

        if (in_array($name, $foreignMethods, true)) {
            $violations[] = ['line' => $line, 'rule' => 'migration.foreign-key', 'message' => 'Do not define database foreign keys or cascades in package migrations.'];
        }

        $argument = $tokens[$i + 3] ?? null;
        $providerDeletionTimestamp = $path === 'packages/chip/database/migrations/2000_07_01_000004_create_chip_bank_accounts_table.php'
            && $name === 'timestamptz'
            && is_array($argument)
            && $argument[0] === T_CONSTANT_ENCAPSED_STRING
            && in_array($argument[1], ["'deleted_at'", '"deleted_at"'], true);

        if ($providerDeletionTimestamp) {
            continue;
        }

        if (in_array($name, $softDeleteMethods, true)
            || (in_array($name, $columnMethods, true)
                && is_array($argument)
                && $argument[0] === T_CONSTANT_ENCAPSED_STRING
                && in_array($argument[1], ["'deleted_at'", '"deleted_at"'], true))) {
            $violations[] = ['line' => $line, 'rule' => 'migration.soft-delete', 'message' => 'Do not add soft-delete columns to package migrations.'];
        }
    }

    return $violations;
}

function migrationPolicyIsBlocking(string $path, string $source, string $rule, array $baseline, bool $strict): bool
{
    if ($strict || $rule === 'migration.jsonb') {
        return true;
    }

    $blob = sha1('blob ' . strlen($source) . "\0" . $source);

    return ($baseline[$path] ?? null) !== $blob;
}

function frozenMigrationDebt(): array
{
    return [
        'packages/promotions/database/migrations/2001_06_01_000001_create_promotions_table.php' => 'ac4a8a84de907a1f3b4d198b91c31c5cdd622ad0',
        'packages/tax/database/migrations/2001_05_01_000001_create_tax_zones_table.php' => 'e0cb7e410cc1df1cf82f951fc6c07740cb59beda',
        'packages/vouchers/database/migrations/2002_05_01_000002_create_voucher_usage_table.php' => '4d273c26ab1bce6d9f7f8f0ed8da5b86dc9f5760',
        'packages/vouchers/database/migrations/2002_05_01_000003_create_voucher_wallets_table.php' => '7e3766b1b863da559a399709560ee7623df4a858',
    ];
}

function migrationDebtErrors(array $baseline): array
{
    $frozen = frozenMigrationDebt();
    $errors = [];

    foreach ($baseline as $path => $blob) {
        if (! is_string($path) || ! is_string($blob) || ($frozen[$path] ?? null) !== $blob) {
            $errors[] = $path;
        }
    }

    return $errors;
}

function checkMigrationPolicy(string $root, bool $strict = false): int
{
    $process = proc_open(
        ['git', '-C', $root, 'ls-files', '-z', '--', 'packages', 'demo/database', 'tests/database'],
        [1 => ['pipe', 'w'], 2 => STDERR],
        $pipes,
    );

    if (! is_resource($process)) {
        throw new RuntimeException('Cannot enumerate tracked migrations.');
    }

    $tracked = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    if (proc_close($process) !== 0 || $tracked === false) {
        throw new RuntimeException('Cannot enumerate tracked migrations.');
    }

    $baselinePath = $root . '/audits/migration-policy-debt.json';
    $baselineSource = file_get_contents($baselinePath);
    if ($baselineSource === false) {
        throw new RuntimeException('Cannot read migration policy debt snapshot.');
    }

    $baseline = json_decode($baselineSource, true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($baseline)) {
        throw new RuntimeException('Invalid migration policy debt snapshot.');
    }
    $invalidDebt = migrationDebtErrors($baseline);
    if ($invalidDebt !== []) {
        throw new RuntimeException('Migration debt may only shrink from the frozen source: ' . implode(', ', $invalidDebt));
    }

    $remainingDebt = [];
    $checked = 0;
    $runtimeChecked = 0;
    $violations = 0;
    $findings = 0;

    foreach (explode("\0", $tracked) as $path) {
        $migration = migrationPolicyPath($path);
        $runtime = runtimePolicyPath($path);
        if (! $migration && ! $runtime) {
            continue;
        }

        $contents = file_get_contents($root . '/' . $path);
        if ($contents === false) {
            throw new RuntimeException('Cannot read ' . $path);
        }

        if ($runtime) {
            $runtimeChecked++;
            foreach (runtimePolicyViolations($contents) as $violation) {
                fwrite(STDERR, sprintf('%s:%d: [%s] %s%s', $path, $violation['line'], $violation['rule'], $violation['message'], PHP_EOL));
                $findings++;
                $violations++;
            }
        }

        if (! $migration) {
            continue;
        }

        $checked++;
        foreach (migrationPolicyViolations($path, $contents) as $violation) {
            $blocking = migrationPolicyIsBlocking($path, $contents, $violation['rule'], $baseline, $strict);
            if (! $blocking) {
                $remainingDebt[$path] = true;
            }
            fwrite(STDERR, sprintf('%s:%d: [%s%s] %s%s', $path, $violation['line'], $violation['rule'], $blocking ? '' : ' (frozen debt)', $violation['message'], PHP_EOL));
            $findings++;
            $violations += (int) $blocking;
        }
    }

    if (! $strict) {
        foreach (array_diff_key($baseline, $remainingDebt) as $path => $blob) {
            fwrite(STDERR, sprintf('%s: Remove stale or changed migration debt entry.%s', $path, PHP_EOL));
            $violations++;
        }
    }

    if ($checked === 0 || $runtimeChecked === 0) {
        throw new RuntimeException('No tracked migrations or package source found.');
    }

    fwrite(STDOUT, sprintf('Checked %d migrations and %d package source files; %d findings, %d blocking.%s', $checked, $runtimeChecked, $findings, $violations, PHP_EOL));

    return $violations === 0 ? 0 : 1;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if ($argc > 2 || ($argc === 2 && $argv[1] !== '--strict')) {
        fwrite(STDERR, 'Usage: php check-migration-policy.php [--strict]' . PHP_EOL);
        exit(2);
    }

    exit(checkMigrationPolicy(dirname(__DIR__, 2), $argc === 2));
}

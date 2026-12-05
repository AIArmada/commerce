<?php

declare(strict_types=1);

function migrationPolicyPath(string $path): bool
{
    return preg_match('~^(?:packages/[^/]+/(?:database/migrations|src/(?:Features/[^/]+/)?Database/Migrations)|(?:demo|tests)/database/migrations)/.+\.php(?:\.stub)?$~D', $path) === 1;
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

    $checked = 0;
    $violations = 0;
    $findings = 0;

    foreach (explode("\0", $tracked) as $path) {
        if (! migrationPolicyPath($path)) {
            continue;
        }

        $contents = file_get_contents($root . '/' . $path);
        if ($contents === false) {
            throw new RuntimeException('Cannot read ' . $path);
        }

        $checked++;
        foreach (migrationPolicyViolations($path, $contents) as $violation) {
            $blocking = $strict || $violation['rule'] === 'migration.jsonb';
            fwrite(STDERR, sprintf('%s:%d: [%s%s] %s%s', $path, $violation['line'], $violation['rule'], $blocking ? '' : ' (audit)', $violation['message'], PHP_EOL));
            $findings++;
            $violations += (int) $blocking;
        }
    }

    if ($checked === 0) {
        throw new RuntimeException('No tracked migrations found.');
    }

    fwrite(STDOUT, sprintf('Checked %d migrations; %d findings, %d blocking.%s', $checked, $findings, $violations, PHP_EOL));

    return $violations === 0 ? 0 : 1;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if ($argc > 2 || ($argc === 2 && $argv[1] !== '--strict')) {
        fwrite(STDERR, 'Usage: php check-migration-policy.php [--strict]' . PHP_EOL);
        exit(2);
    }

    exit(checkMigrationPolicy(dirname(__DIR__, 2), $argc === 2));
}

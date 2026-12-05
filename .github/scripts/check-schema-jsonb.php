<?php

declare(strict_types=1);

function schemaJsonbMigrationPath(string $path): bool
{
    return preg_match('~^(?:packages/[^/]+/database|(?:demo|tests)/database)/migrations/.+\.php(?:\.stub)?$~D', $path) === 1;
}

function schemaPlainJsonCallLines(string $source): array
{
    $tokens = array_values(array_filter(
        token_get_all($source),
        static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
    ));
    $lines = [];

    for ($i = 0, $count = count($tokens); $i + 2 < $count; $i++) {
        $operator = $tokens[$i];
        $method = $tokens[$i + 1];

        if (is_array($operator)
            && in_array($operator[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            && is_array($method)
            && $method[0] === T_STRING
            && strcasecmp($method[1], 'json') === 0
            && $tokens[$i + 2] === '(') {
            $lines[] = $method[2];
        }
    }

    return $lines;
}

function checkSchemaJsonb(string $root): int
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

    foreach (explode("\0", $tracked) as $path) {
        if (! schemaJsonbMigrationPath($path)) {
            continue;
        }

        $contents = file_get_contents($root . '/' . $path);
        if ($contents === false) {
            throw new RuntimeException('Cannot read ' . $path);
        }

        $checked++;
        foreach (schemaPlainJsonCallLines($contents) as $line) {
            fwrite(STDERR, $path . ':' . $line . ': Use jsonb() instead of json() in migrations.' . PHP_EOL);
            $violations++;
        }
    }

    if ($checked === 0) {
        throw new RuntimeException('No tracked migrations found.');
    }

    fwrite(STDOUT, sprintf('Checked %d migrations; %d plain JSON calls.%s', $checked, $violations, PHP_EOL));

    return $violations === 0 ? 0 : 1;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(checkSchemaJsonb(dirname(__DIR__, 2)));
}

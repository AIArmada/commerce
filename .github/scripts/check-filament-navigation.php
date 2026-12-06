<?php

declare(strict_types=1);

function navigationTokens(string $source): array
{
    return array_values(array_filter(token_get_all($source), static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
}

function navigationTokenIs(array|string|null $token, int $type): bool
{
    return is_array($token) && $token[0] === $type;
}

function staticNavigationGroupLines(string $source): array
{
    $tokens = navigationTokens($source);
    $lines = [];
    $types = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_ARRAY, T_CALLABLE, T_NS_SEPARATOR, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY];

    foreach ($tokens as $index => $token) {
        if (! navigationTokenIs($token, T_STATIC)) {
            continue;
        }

        $cursor = $index + 1;
        while (isset($tokens[$cursor]) && (in_array($tokens[$cursor], ['?', '|', '&', '(', ')'], true) || (is_array($tokens[$cursor]) && in_array($tokens[$cursor][0], $types, true)))) {
            $cursor++;
        }

        if (! navigationTokenIs($tokens[$cursor] ?? null, T_VARIABLE)) {
            continue;
        }

        $depth = 0;
        $expectVariable = true;
        for (; isset($tokens[$cursor]); $cursor++) {
            $part = $tokens[$cursor];
            if ($depth === 0 && $part === ';') {
                break;
            }
            if ($depth === 0 && $expectVariable && navigationTokenIs($part, T_VARIABLE)) {
                if ($part[1] === '$navigationGroup') {
                    $lines[] = $part[2];
                }
                $expectVariable = false;
            }
            if (in_array($part, ['[', '(', '{'], true)) {
                $depth++;
            } elseif (in_array($part, [']', ')', '}'], true)) {
                $depth--;
                if ($depth < 0) {
                    break;
                }
            } elseif ($depth === 0 && $part === ',') {
                $expectVariable = true;
            }
        }
    }

    return $lines;
}

function flatNavigationGroupLines(string $source): array
{
    $tokens = navigationTokens($source);
    $lines = [];

    foreach ($tokens as $index => $token) {
        if (! navigationTokenIs($token, T_RETURN)) {
            continue;
        }

        $cursor = $index + 1;
        if (navigationTokenIs($tokens[$cursor] ?? null, T_ARRAY)) {
            $cursor++;
        }
        if (! in_array($tokens[$cursor] ?? null, ['[', '('], true)) {
            continue;
        }

        $depth = 1;
        $atKey = true;
        for ($cursor++; isset($tokens[$cursor]) && $depth > 0; $cursor++) {
            $part = $tokens[$cursor];
            if ($depth === 1 && $atKey && navigationTokenIs($part, T_CONSTANT_ENCAPSED_STRING)
                && in_array($part[1], ["'navigation_group'", '"navigation_group"'], true)
                && navigationTokenIs($tokens[$cursor + 1] ?? null, T_DOUBLE_ARROW)) {
                $lines[] = $part[2];
            }
            if ($depth === 1) {
                $atKey = $part === ',';
            }
            if (in_array($part, ['[', '(', '{'], true)) {
                $depth++;
            } elseif (in_array($part, [']', ')', '}'], true)) {
                $depth--;
            }
        }

        break;
    }

    return $lines;
}

function navigationArrayEntries(array $tokens, int $offset): ?array
{
    if (navigationTokenIs($tokens[$offset] ?? null, T_ARRAY)) {
        $offset++;
        if (($tokens[$offset] ?? null) !== '(') {
            return null;
        }
    } elseif (($tokens[$offset] ?? null) !== '[') {
        return null;
    }

    $entries = [];
    $stack = [$tokens[$offset] === '[' ? ']' : ')'];
    $atKey = true;
    $closing = ['[' => ']', '(' => ')', '{' => '}'];

    for ($cursor = $offset + 1; isset($tokens[$cursor]); $cursor++) {
        $token = $tokens[$cursor];
        if (count($stack) === 1 && $atKey && navigationTokenIs($token, T_CONSTANT_ENCAPSED_STRING)
            && navigationTokenIs($tokens[$cursor + 1] ?? null, T_DOUBLE_ARROW)) {
            $entries[] = [substr($token[1], 1, -1), $cursor + 2];
        }
        if (count($stack) === 1) {
            $atKey = $token === ',';
        }
        if (is_string($token) && isset($closing[$token])) {
            $stack[] = $closing[$token];
        } elseif (is_string($token) && in_array($token, [']', ')', '}'], true)) {
            if (array_pop($stack) !== $token) {
                return null;
            }
            if ($stack === []) {
                return ['entries' => $entries, 'end' => $cursor];
            }
        } elseif (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
            $stack[] = '}';
        }
    }

    return null;
}

function navigationConfigErrors(string $source): array
{
    $tokens = navigationTokens($source);
    $depth = 0;
    $root = null;
    foreach ($tokens as $index => $token) {
        if ($depth === 0 && navigationTokenIs($token, T_RETURN)) {
            $root = navigationArrayEntries($tokens, $index + 1);
            break;
        }
        if (in_array($token, ['{', '(', '['], true)) {
            $depth++;
        } elseif (in_array($token, ['}', ')', ']'], true)) {
            $depth--;
        }
    }

    if ($root === null || ($tokens[$root['end'] + 1] ?? null) !== ';') {
        return ['Canonical config must return a literal array.'];
    }

    $navigation = array_values(array_filter($root['entries'], static fn (array $entry): bool => $entry[0] === 'navigation'));
    if (count($navigation) !== 1) {
        return ['Expected exactly one root navigation key.'];
    }

    $nested = navigationArrayEntries($tokens, $navigation[0][1]);
    if ($nested === null || ! in_array($tokens[$nested['end'] + 1] ?? null, [',', ']', ')'], true)) {
        return ['Navigation config must be a literal nested array.'];
    }

    $groups = array_values(array_filter($nested['entries'], static fn (array $entry): bool => $entry[0] === 'group'));

    return count($groups) === 1 ? [] : ['Expected exactly one navigation.group key.'];
}

function canonicalNavigationConfig(string $package): ?string
{
    $name = basename($package);
    if ($name === 'filament-membership' && ! is_dir($package . '/config')) {
        return null;
    }

    return $package . '/config/' . $name . '.php';
}

function checkFilamentNavigation(string $root): int
{
    $checked = 0;
    $violations = 0;
    foreach (glob($root . '/packages/filament-*', GLOB_ONLYDIR) ?: [] as $package) {
        if (! is_file($package . '/composer.json')) {
            continue;
        }

        $canonical = canonicalNavigationConfig($package);
        if ($canonical !== null && ! is_file($canonical)) {
            fwrite(STDERR, substr($canonical, strlen($root) + 1) . ": missing canonical navigation config.\n");
            $violations++;
        }

        foreach (['src', 'config'] as $directory) {
            $path = $package . '/' . $directory;
            if (! is_dir($path)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = file_get_contents($file->getPathname());
                if ($source === false) {
                    throw new RuntimeException('Cannot read ' . $file->getPathname());
                }
                $checked++;
                if ($file->getPathname() === $canonical) {
                    foreach (navigationConfigErrors($source) as $error) {
                        fwrite(STDERR, substr($canonical, strlen($root) + 1) . ': ' . $error . "\n");
                        $violations++;
                    }
                }
                $lines = $directory === 'src' ? staticNavigationGroupLines($source) : flatNavigationGroupLines($source);
                foreach ($lines as $line) {
                    $message = $directory === 'src' ? 'Use config-driven navigation instead of a static $navigationGroup declaration.' : 'Use nested navigation.group instead of a flat navigation_group config key.';
                    fwrite(STDERR, sprintf("%s:%d: %s\n", substr($file->getPathname(), strlen($root) + 1), $line, $message));
                    $violations++;
                }
            }
        }
    }

    if ($checked === 0) {
        throw new RuntimeException('No Filament source or config files found.');
    }

    fwrite(STDOUT, sprintf("Checked %d Filament source and config files; %d navigation violations.\n", $checked, $violations));

    return (int) ($violations > 0);
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(checkFilamentNavigation(dirname(__DIR__, 2)));
}

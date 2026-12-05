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

function checkFilamentNavigation(string $root): int
{
    $checked = 0;
    $violations = 0;
    foreach (glob($root . '/packages/filament-*', GLOB_ONLYDIR) ?: [] as $package) {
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

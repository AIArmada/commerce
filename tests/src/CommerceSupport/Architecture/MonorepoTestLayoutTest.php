<?php

declare(strict_types=1);

it('keeps all package tests in the root monorepo test suite', function (): void {
    $root = dirname(__DIR__, 4);

    expect(glob($root . '/packages/*/tests', GLOB_ONLYDIR) ?: [])->toBe([]);
});

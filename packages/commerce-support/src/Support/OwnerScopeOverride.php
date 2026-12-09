<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Support;

use Illuminate\Http\Request;
use Throwable;

final class OwnerScopeOverride
{
    private const string REQUEST_KEY = '__commerce_owner_scope_override__';

    private static bool $fallbackSuppressIncludeGlobal = false;

    public static function withoutIncludeGlobal(callable $callback): mixed
    {
        $previous = self::read();

        self::write(true);

        try {
            return $callback();
        } finally {
            self::write($previous);
        }
    }

    public static function suppressIncludeGlobal(): bool
    {
        return self::read();
    }

    /**
     * Flush override state at an application lifecycle boundary.
     *
     * @internal Octane lifecycle integration only.
     */
    public static function flushState(): void
    {
        self::$fallbackSuppressIncludeGlobal = false;

        $request = self::httpRequest();

        if ($request !== null) {
            $request->attributes->remove(self::REQUEST_KEY);
        }
    }

    private static function read(): bool
    {
        $request = self::httpRequest();

        if ($request !== null) {
            return (bool) $request->attributes->get(self::REQUEST_KEY, false);
        }

        return self::$fallbackSuppressIncludeGlobal;
    }

    private static function write(bool $value): void
    {
        $request = self::httpRequest();

        if ($request !== null) {
            $request->attributes->set(self::REQUEST_KEY, $value);

            return;
        }

        self::$fallbackSuppressIncludeGlobal = $value;
    }

    private static function httpRequest(): ?Request
    {
        try {
            $request = app('request');

            return $request instanceof Request ? $request : null;
        } catch (Throwable) {
            return null;
        }
    }
}

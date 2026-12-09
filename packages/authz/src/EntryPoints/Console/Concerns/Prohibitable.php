<?php

declare(strict_types=1);

namespace AIArmada\Authz\EntryPoints\Console\Concerns;

trait Prohibitable
{
    protected static bool $prohibited = false;

    public static function prohibit(bool $prohibit = true): void
    {
        static::$prohibited = $prohibit;
    }

    public static function isProhibited(): bool
    {
        return static::$prohibited;
    }

    protected function initializeProhibitable(): bool
    {
        if (! static::$prohibited) {
            return true;
        }

        $this->components->error('This command is prohibited in this environment.');

        return false;
    }
}

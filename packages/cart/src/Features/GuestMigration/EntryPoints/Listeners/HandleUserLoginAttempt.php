<?php

declare(strict_types=1);

namespace AIArmada\Cart\Features\GuestMigration\EntryPoints\Listeners;

use Illuminate\Auth\Events\Attempting;
use Illuminate\Support\Facades\Auth;

final class HandleUserLoginAttempt
{
    public const PRE_LOGIN_SESSION_KEY = 'cart.pre_login_session_id';

    public function handle(Attempting $event): void
    {
        if (Auth::check()) {
            return;
        }

        if (! app()->bound('session')) {
            return;
        }

        $currentSessionId = session()->getId();

        if (is_string($currentSessionId) && $currentSessionId !== '') {
            session()->put(self::PRE_LOGIN_SESSION_KEY, $currentSessionId);
        }
    }
}

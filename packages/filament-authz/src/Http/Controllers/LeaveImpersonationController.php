<?php

declare(strict_types=1);

namespace AIArmada\FilamentAuthz\Http\Controllers;

use AIArmada\Authz\Features\Impersonation\Api\ImpersonationApi;
use Illuminate\Http\RedirectResponse;

class LeaveImpersonationController
{
    public function __invoke(ImpersonationApi $manager): RedirectResponse
    {
        if (! $manager->isImpersonating()) {
            return redirect('/');
        }

        $backTo = $manager->getBackTo();

        if (! $manager->leave()) {
            return redirect('/')->withErrors(['impersonation' => 'Unable to end impersonation.']);
        }

        return redirect($manager->sanitizeBackToUrl($backTo))->with('status', 'Impersonation ended.');
    }
}

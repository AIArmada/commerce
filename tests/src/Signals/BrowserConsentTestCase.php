<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals;

abstract class BrowserConsentTestCase extends SignalsTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('signals.integrations.browser.consent.enabled', true);
    }
}

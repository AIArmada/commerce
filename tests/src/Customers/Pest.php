<?php

declare(strict_types=1);

beforeEach(function (): void {
    config()->set('customers.owner.enabled', true);
    config()->set('customers.owner.include_global', false);
});

<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Traits\ValidatesConfiguration;

it('respects configuration validation in the production console', function (bool $enabled): void {
    $environment = app()->environment();
    $previous = config('chip.validate_config');
    app()->instance('env', 'production');
    config()->set('chip.validate_config', $enabled);

    $validator = new class
    {
        use ValidatesConfiguration;

        /**
         * @param  array<string>  $requiredKeys
         */
        public function validate(string $configFile, array $requiredKeys): void
        {
            $this->validateConfiguration($configFile, $requiredKeys);
        }
    };

    try {
        $validate = fn () => $validator->validate('chip', ['unit_test_missing_key']);

        if ($enabled) {
            expect($validate)->toThrow(RuntimeException::class, 'Required configuration key [chip.unit_test_missing_key] is not set.');
        } else {
            expect($validate)->not->toThrow(RuntimeException::class);
        }
    } finally {
        app()->instance('env', $environment);
        config()->set('chip.validate_config', $previous);
    }
})->with([
    'disabled' => false,
    'enabled' => true,
]);

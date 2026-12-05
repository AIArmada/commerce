<?php

declare(strict_types=1);

use AIArmada\FilamentAuthz\FilamentAuthzPlugin;

describe('FilamentAuthzPlugin', function (): void {
    it('scopes plugin state to one container lifecycle', function (): void {
        $first = app(FilamentAuthzPlugin::class);

        expect(app(FilamentAuthzPlugin::class))->toBe($first);

        app()->forgetScopedInstances();

        expect(app(FilamentAuthzPlugin::class))->not->toBe($first);
    });
});

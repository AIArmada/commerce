<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Support\AuthzScopeContext;

describe('AuthzScopeContext', function (): void {
    beforeEach(function (): void {
        AuthzScopeContext::clear();
    });

    it('stores, tracks and clears scope overrides', function (): void {
        expect(AuthzScopeContext::hasOverride())->toBeFalse();

        AuthzScopeContext::set('scope-a');

        expect(AuthzScopeContext::resolve())->toBe('scope-a')
            ->and(AuthzScopeContext::hasOverride())->toBeTrue();

        AuthzScopeContext::clear();

        expect(AuthzScopeContext::resolve())->toBeNull()
            ->and(AuthzScopeContext::hasOverride())->toBeFalse();
    });

    it('restores previous scope after withScope', function (): void {
        AuthzScopeContext::set('scope-before');

        $resolvedInside = AuthzScopeContext::withScope('scope-inside', function (): string | int | null {
            return AuthzScopeContext::resolve();
        });

        expect($resolvedInside)->toBe('scope-inside')
            ->and(AuthzScopeContext::resolve())->toBe('scope-before');
    });
});

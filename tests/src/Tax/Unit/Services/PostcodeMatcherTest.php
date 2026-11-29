<?php

declare(strict_types=1);

use AIArmada\Tax\Services\PostcodeMatcher;

it('normalizes padded and mixed-case postcode inputs', function (): void {
    expect(PostcodeMatcher::matches(' 50000 ', '50000'))->toBeTrue()
        ->and(PostcodeMatcher::matches('sw1a 1aa', 'SW1A 1AA'))->toBeTrue()
        ->and(PostcodeMatcher::matches(' sw1a 1aa ', 'SW1A 1AA'))->toBeTrue();
});

it('normalizes ranges and rejects unsupported spaced or ZIP+4 ranges', function (): void {
    expect(PostcodeMatcher::matches(' 43000 ', '40000-49999'))->toBeTrue()
        ->and(PostcodeMatcher::matches('sw1a5', 'SW1A1-SW1A9'))->toBeTrue()
        ->and(PostcodeMatcher::matches('10001-1234', '10000-19999'))->toBeFalse()
        ->and(PostcodeMatcher::matches('SW1A 5', 'SW1A1-SW1A9'))->toBeFalse();
});

it('matches spaced and ZIP+4 postcodes exactly or by wildcard', function (): void {
    expect(PostcodeMatcher::matches('SW1A 1AA', 'SW1A 1AA'))->toBeTrue()
        ->and(PostcodeMatcher::matches('SW1A 1AA', 'SW1A*'))->toBeTrue()
        ->and(PostcodeMatcher::matches('10001-1234', '10001-1234'))->toBeTrue()
        ->and(PostcodeMatcher::matches('10001-1234', '10001-*'))->toBeTrue()
        ->and(PostcodeMatcher::matches('10001-9999', '10002-*'))->toBeFalse();
});

it('treats question marks and brackets literally', function (): void {
    expect(PostcodeMatcher::matches('A?C', 'A?*'))->toBeTrue()
        ->and(PostcodeMatcher::matches('AXC', 'A?*'))->toBeFalse()
        ->and(PostcodeMatcher::matches('A[B]C', 'A[B]*'))->toBeTrue()
        ->and(PostcodeMatcher::matches('ABC', 'A[B]*'))->toBeFalse();
});

it('matches multiple wildcards without regex backtracking semantics', function (): void {
    expect(PostcodeMatcher::matches('A1B2C3D', 'A*1*B*2*C*3*D'))->toBeTrue()
        ->and(PostcodeMatcher::matches('A1B2C3D', '*1*2*3*X'))->toBeFalse()
        ->and(PostcodeMatcher::matches('A1B2C3D', 'A*D'))->toBeTrue();
});

it('bounds oversized postcode and pattern input', function (): void {
    expect(PostcodeMatcher::matches(str_repeat('9', 256), '*'))->toBeFalse()
        ->and(PostcodeMatcher::matches('99999', str_repeat('*', 256)))->toBeFalse();
});

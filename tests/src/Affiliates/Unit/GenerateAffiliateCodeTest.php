<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Queries\GenerateAffiliateCode;
use AIArmada\Affiliates\States\Active;
use Illuminate\Support\Str;

describe('GenerateAffiliateCode', function (): void {
    describe('handle', function (): void {
        test('generates code with name prefix', function (): void {
            $action = new GenerateAffiliateCode;

            $code = $action->handle('John Smith');

            expect($code)->toBeString();
            expect(mb_strlen($code))->toBeGreaterThanOrEqual(7);
            expect($code)->toMatch('/^[A-Za-z0-9]+$/');
        });

        test('uses AFF prefix for absent or empty normalized names', function (): void {
            $action = new GenerateAffiliateCode;

            foreach ([$action->handle(), $action->handle(''), $action->handle('---'), $action->handle('   ')] as $code) {
                expect($code)->toStartWith('AFF');
                expect(mb_strlen($code))->toBe(7);
            }
        });

        test('truncates long names to 6 characters', function (): void {
            $action = new GenerateAffiliateCode;

            $code = $action->handle('Alexander The Great');

            expect(mb_strlen($code))->toBe(10);
        });

        test('generates unique code when collision occurs', function (): void {
            $existingAffiliate = Affiliate::create([
                'code' => 'TESTAB1234',
                'name' => 'Existing Test',
                'contact_email' => 'existing@test.com',
                'status' => Active::class,
                'commission_type' => 'percentage',
                'commission_rate' => 1000,
                'currency' => 'USD',
            ]);

            $action = new GenerateAffiliateCode;

            Str::createRandomStringsUsingSequence(['1234', '5678']);

            try {
                $code = $action->handle('Test AB');

                expect($code)->toBe('testab5678');
                expect(mb_strtolower($code))->not->toBe(mb_strtolower($existingAffiliate->code));
            } finally {
                Str::createRandomStringsNormally();
            }
        });

        test('handles unicode characters in name', function (): void {
            $action = new GenerateAffiliateCode;

            $code = $action->handle('José García');

            expect($code)->toBeString();
            expect(mb_strlen($code))->toBeGreaterThanOrEqual(7);
            expect($code)->toMatch('/^[A-Za-z0-9]+$/');
        });

        test('handles numbers in name', function (): void {
            $action = new GenerateAffiliateCode;

            $code = $action->handle('Affiliate123');

            expect($code)->toBeString();
            expect(mb_strlen($code))->toBeGreaterThanOrEqual(7);
        });

        test('handles mixed case consistently', function (): void {
            $action = new GenerateAffiliateCode;

            $code = $action->handle('JoHn DoE');

            expect($code)->toMatch('/^[A-Za-z0-9]+$/');
        });
    });
});

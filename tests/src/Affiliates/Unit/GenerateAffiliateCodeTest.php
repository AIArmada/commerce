<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Queries\GenerateAffiliateCode;
use AIArmada\Affiliates\States\Active;

describe('GenerateAffiliateCode', function (): void {
    describe('handle', function (): void {
        test('generates code with name prefix', function (): void {
            $action = new GenerateAffiliateCode;

            $code = $action->handle('John Smith');

            expect($code)->toBeString();
            expect(mb_strlen($code))->toBeGreaterThanOrEqual(7);
            expect($code)->toMatch('/^[A-Za-z0-9]+$/');
        });

        test('generates code with empty name uses AFF prefix', function (): void {
            $action = new GenerateAffiliateCode;

            $code = $action->handle('');

            expect($code)->toStartWith('AFF');
            expect(mb_strlen($code))->toBe(7);
        });

        test('generates code with no argument uses AFF prefix', function (): void {
            $action = new GenerateAffiliateCode;

            $code = $action->handle();

            expect($code)->toStartWith('AFF');
        });

        test('generates code with only dashes uses AFF prefix', function (): void {
            $action = new GenerateAffiliateCode;

            $code = $action->handle('---');

            expect($code)->toStartWith('AFF');
        });

        test('generates code with whitespace only uses AFF prefix', function (): void {
            $action = new GenerateAffiliateCode;

            $code = $action->handle('   ');

            expect($code)->toStartWith('AFF');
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

            $codes = [];
            for ($i = 0; $i < 10; $i++) {
                $code = $action->handle('Test AB');
                $codes[] = $code;
            }

            expect(count($codes))->toBe(count(array_unique($codes)));

            expect(in_array($existingAffiliate->code, $codes, true))->toBeFalse();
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

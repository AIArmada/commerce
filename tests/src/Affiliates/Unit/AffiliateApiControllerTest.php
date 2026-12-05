<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Identity\EntryPoints\Http\AffiliateApiController;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Links\Models\Link;
use Illuminate\Http\Request;

beforeEach(function (): void {
    $this->affiliate = Affiliate::create([
        'code' => 'API-TEST-' . uniqid(),
        'name' => 'API Test Affiliate',
        'contact_email' => 'api@example.com',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $this->controller = app(AffiliateApiController::class);
});

describe('AffiliateApiController', function (): void {

    describe('summary', function (): void {
        test('returns affiliate summary', function (): void {
            $response = $this->controller->summary($this->affiliate->code);

            expect($response->getStatusCode())->toBe(200);

            $data = json_decode($response->getContent(), true);
            expect($data)->toBeArray();
        });

        test('returns 404 for unknown affiliate code', function (): void {
            $response = $this->controller->summary('NONEXISTENT-CODE');

            expect($response->getStatusCode())->toBe(404);

            $data = json_decode($response->getContent(), true);
            expect($data['message'])->toBe('Affiliate not found');
        });

        test('blocks cross-tenant reads when owner scoping is enabled', function (): void {
            config()->set('affiliates.owner.enabled', true);
            config()->set('affiliates.owner.include_global', false);

            $ownerA = User::query()->create([
                'name' => 'Owner A',
                'email' => 'affiliate-api-owner-a@example.com',
                'password' => 'secret',
            ]);

            $ownerB = User::query()->create([
                'name' => 'Owner B',
                'email' => 'affiliate-api-owner-b@example.com',
                'password' => 'secret',
            ]);

            $affiliateA = new Affiliate([
                'code' => 'API-OWNER-A-' . uniqid(),
                'name' => 'Affiliate A',
                'contact_email' => 'a@example.com',
                'status' => Active::class,
                'commission_type' => CommissionType::Percentage,
                'commission_rate' => 1000,
                'currency' => 'USD',
            ]);
            $affiliateA->forceFill([
                'owner_type' => $ownerA->getMorphClass(),
                'owner_id' => $ownerA->getKey(),
            ]);
            OwnerContext::withOwner($ownerA, fn () => $affiliateA->save());

            $ownResponse = OwnerContext::withOwner($ownerA, fn () => $this->controller->summary($affiliateA->code));
            $response = OwnerContext::withOwner($ownerB, fn () => $this->controller->summary($affiliateA->code));

            expect($ownResponse->getStatusCode())->toBe(200);
            expect($response->getStatusCode())->toBe(404);
        });

        test('blocks summary when owner context is not available', function (): void {
            config()->set('affiliates.owner.enabled', true);
            config()->set('affiliates.owner.include_global', false);
            app()->forgetInstance(OwnerResolverInterface::class);

            $response = $this->controller->summary($this->affiliate->code);

            expect($response->getStatusCode())->toBe(400);
            expect(json_decode($response->getContent(), true)['message'])->toBe('Owner context required');
        });
    });

    describe('links', function (): void {
        beforeEach(function (): void {
            config()->set('affiliates.links.allowed_hosts', ['example.com']);
        });

        test('generates affiliate link', function (): void {
            $request = Request::create('/api/affiliates/links', 'POST', [
                'url' => 'https://example.com/products',
            ]);

            $response = $this->controller->links($this->affiliate->code, $request);

            expect($response->getStatusCode())->toBe(200);

            $data = json_decode($response->getContent(), true);
            expect($data)->toHaveKey('link');
            expect($data['link'])->toContain('/go/')
                ->and(parse_url($data['link'], PHP_URL_QUERY))->toBeNull();
            expect(AffiliateLink::query()->count())->toBe(1);
        });

        test('persists canonical subject fields on generated links', function (): void {
            $request = Request::create('/api/affiliates/links', 'POST', [
                'url' => 'https://example.com/products',
                'subject_type' => 'product',
                'subject_key' => 'product:sku-123',
                'subject_id' => '11111111-1111-4111-8111-000000000015',
                'subject_instance' => 'web',
                'subject_title_snapshot' => 'SKU 123',
                'subject_metadata' => [
                    'category' => 'featured',
                ],
            ]);

            $response = $this->controller->links($this->affiliate->code, $request);

            expect($response->getStatusCode())->toBe(200);

            $link = AffiliateLink::query()->sole();

            expect($link->subject_type)->toBe('product')
                ->and($link->subject_key)->toBe('product:sku-123')
                ->and($link->subject_instance)->toBe('web')
                ->and($link->subject_title_snapshot)->toBe('SKU 123')
                ->and($link->subject_id)->toBe('11111111-1111-4111-8111-000000000015')
                ->and(data_get($link->subject_metadata, 'subject_id'))->toBeNull();
        });

        test('generates link with default URL', function (): void {
            $appHost = (string) parse_url(url('/'), PHP_URL_HOST);
            config()->set('affiliates.links.allowed_hosts', array_filter(['example.com', $appHost]));

            $request = Request::create('/api/affiliates/links', 'POST');

            $response = $this->controller->links($this->affiliate->code, $request);

            expect($response->getStatusCode())->toBe(200);

            $data = json_decode($response->getContent(), true);
            expect($data)->toHaveKey('link');
        });

        test('generates link with custom params', function (): void {
            $request = Request::create('/api/affiliates/links', 'POST', [
                'url' => 'https://example.com/products',
                'params' => ['campaign' => 'summer'],
            ]);

            $response = $this->controller->links($this->affiliate->code, $request);

            expect($response->getStatusCode())->toBe(200);

            $data = json_decode($response->getContent(), true);
            expect($data['link'])->toContain('/go/');
            expect(Link::query()->latest()->first()->parameters['campaign'])->toBe('summer');
        });

        test('returns 404 for unknown affiliate code', function (): void {
            $request = Request::create('/api/affiliates/links', 'POST');

            $response = $this->controller->links('NONEXISTENT-CODE', $request);

            expect($response->getStatusCode())->toBe(404);

            $data = json_decode($response->getContent(), true);
            expect($data['message'])->toBe('Affiliate not found');
        });

        test('generates link with an explicit expiry', function (): void {
            $request = Request::create('/api/affiliates/links', 'POST', [
                'url' => 'https://example.com/products',
                'expires_at' => now()->addDay()->toIso8601String(),
            ]);

            $response = $this->controller->links($this->affiliate->code, $request);

            expect($response->getStatusCode())->toBe(200);

            $data = json_decode($response->getContent(), true);
            expect($data)->toHaveKey('link');
        });

        test('rejects non-http tracking link schemes', function (): void {
            $request = Request::create('/api/affiliates/links', 'POST', [
                'url' => 'javascript:alert(1)',
            ]);

            $response = $this->controller->links($this->affiliate->code, $request);

            expect($response->getStatusCode())->toBe(422);
            expect(json_decode($response->getContent(), true))->toHaveKey('message');
        });

        test('requires owner context when owner scoping is enabled', function (): void {
            config()->set('affiliates.owner.enabled', true);
            config()->set('affiliates.owner.include_global', false);
            app()->forgetInstance(OwnerResolverInterface::class);

            $request = Request::create('/api/affiliates/links', 'POST');

            $response = $this->controller->links($this->affiliate->code, $request);

            expect($response->getStatusCode())->toBe(400);
            expect(json_decode($response->getContent(), true)['message'])->toBe('Owner context required');
        });
    });

    describe('creatives', function (): void {
        test('returns empty creatives for affiliate without metadata', function (): void {
            $response = $this->controller->creatives($this->affiliate->code);

            expect($response->getStatusCode())->toBe(200);

            $data = json_decode($response->getContent(), true);
            expect($data['creatives'])->toBeArray();
            expect($data['creatives'])->toBeEmpty();
        });

        test('returns creatives from metadata', function (): void {
            $this->affiliate->update([
                'metadata' => [
                    'creatives' => [
                        ['type' => 'banner', 'url' => 'https://example.com/banner.jpg'],
                        ['type' => 'text', 'content' => 'Best deals!'],
                    ],
                ],
            ]);

            $response = $this->controller->creatives($this->affiliate->code);

            expect($response->getStatusCode())->toBe(200);

            $data = json_decode($response->getContent(), true);
            expect($data['creatives'])->toHaveCount(2);
            expect($data['creatives'][0]['type'])->toBe('banner');
        });

        test('normalizes malformed creative metadata to an empty array', function (): void {
            $this->affiliate->update(['metadata' => ['creatives' => 'invalid']]);

            $response = $this->controller->creatives($this->affiliate->code);

            expect($response->getStatusCode())->toBe(200)
                ->and(json_decode($response->getContent(), true)['creatives'])->toBe([]);
        });

        test('returns 404 for unknown affiliate code', function (): void {
            $response = $this->controller->creatives('NONEXISTENT-CODE');

            expect($response->getStatusCode())->toBe(404);

            $data = json_decode($response->getContent(), true);
            expect($data['message'])->toBe('Affiliate not found');
        });

        test('requires owner context when owner scoping is enabled', function (): void {
            config()->set('affiliates.owner.enabled', true);
            config()->set('affiliates.owner.include_global', false);
            app()->forgetInstance(OwnerResolverInterface::class);

            $response = $this->controller->creatives($this->affiliate->code);

            expect($response->getStatusCode())->toBe(400);
            expect(json_decode($response->getContent(), true)['message'])->toBe('Owner context required');
        });
    });
});

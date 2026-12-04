<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Chip\Feature;

use AIArmada\Chip\Support\ChipWebhookOwnerResolver;
use AIArmada\Commerce\Tests\Fixtures\Models\User;

describe('ChipWebhookOwnerResolver', function (): void {
    it('returns null for missing brand_id', function (): void {
        $owner = ChipWebhookOwnerResolver::resolveFromPayload([]);

        expect($owner)->toBeNull();
    });

    it('returns null when brand_id is not in the map', function (): void {
        $owner = ChipWebhookOwnerResolver::resolveFromPayload([
            'brand_id' => 'unknown-brand',
        ]);

        expect($owner)->toBeNull();
    });

    it('returns null when brand_id map is empty', function (): void {
        config()->set('chip.owner.webhook_brand_id_map', []);

        $owner = ChipWebhookOwnerResolver::resolveFromPayload([
            'brand_id' => 'brand-xyz',
        ]);

        expect($owner)->toBeNull();
    });

    it('returns null when brand_id map entry is malformed', function (): void {
        config()->set('chip.owner.webhook_brand_id_map', [
            'brand-xyz' => 'not-an-array',
        ]);

        $owner = ChipWebhookOwnerResolver::resolveFromPayload([
            'brand_id' => 'brand-xyz',
        ]);

        expect($owner)->toBeNull();
    });

    it('returns null when brand_id map has no owner_type', function (): void {
        config()->set('chip.owner.webhook_brand_id_map', [
            'brand-xyz' => ['owner_id' => 'owner-123'],
        ]);

        $owner = ChipWebhookOwnerResolver::resolveFromPayload([
            'brand_id' => 'brand-xyz',
        ]);

        expect($owner)->toBeNull();
    });

    it('extracts brand_id from nested purchase payload', function (): void {
        $owner = User::factory()->create();

        config()->set('chip.owner.webhook_brand_id_map', [
            'nested-brand' => ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey()],
        ]);

        $payload = ['purchase' => ['brand_id' => 'nested-brand']];

        $resolved = ChipWebhookOwnerResolver::resolveFromPayload($payload);

        expect(ChipWebhookOwnerResolver::brandIdFromPayload($payload))->toBe('nested-brand')
            ->and($resolved)->toBeInstanceOf(User::class)
            ->and($resolved?->getMorphClass())->toBe($owner->getMorphClass())
            ->and($resolved?->getKey())->toBe($owner->getKey());
    });
});

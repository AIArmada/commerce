<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Programs\EntryPoints\Http\ProgramCatalogController;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Support\Catalog\CatalogCursor;

beforeEach(function (): void {
    $this->controller = app(ProgramCatalogController::class);

    $this->program = AffiliateProgram::create([
        'name' => 'Public Catalog Program',
        'slug' => 'public-catalog-' . uniqid(),
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Public,
        'requires_approval' => false,
        'commission_type' => CommissionType::Percentage,
        'default_commission_rate_basis_points' => 1000,
    ]);
});

describe('ProgramCatalogController', function (): void {
    test('index lists available programs', function (): void {
        $response = $this->controller->index();

        expect($response->getStatusCode())->toBe(200);

        $ids = collect(json_decode($response->getContent(), true)['data'])->pluck('program_id');
        expect($ids)->toContain((string) $this->program->getKey());
    });

    test('show returns snapshot with resolved base rate', function (): void {
        $response = $this->controller->show((string) $this->program->getKey());

        expect($response->getStatusCode())->toBe(200);

        $data = json_decode($response->getContent(), true);
        expect($data['program_id'])->toBe((string) $this->program->getKey());
        expect($data['base']['default_rate_bp'])->toBe(1000);
        expect($data['subjects'])->toBeArray();
        expect($data['variable_extras'])->toHaveKeys(['volume_tiers', 'promotions']);
    });

    test('show returns 404 for non-public programs', function (): void {
        $draft = AffiliateProgram::create([
            'name' => 'Draft Program',
            'slug' => 'draft-catalog-' . uniqid(),
            'status' => ProgramStatus::Draft,
            'visibility' => ProgramVisibility::Public,
        ]);

        expect($this->controller->show((string) $draft->getKey())->getStatusCode())->toBe(404);
        expect($this->controller->show('11111111-1111-4111-8111-000000000017')->getStatusCode())->toBe(404)
            ->and($this->controller->show('no-such-id')->getStatusCode())->toBe(404);
    });

    test('returns 404 when catalog is disabled', function (): void {
        config()->set('affiliates.catalog.enabled', false);

        expect($this->controller->index()->getStatusCode())->toBe(404);
        expect($this->controller->show((string) $this->program->getKey())->getStatusCode())->toBe(404);
    });

    test('rejects a structurally valid cursor containing a non UUID program identity', function (): void {
        request()->query->set('cursor', CatalogCursor::encode(['id' => 'not-a-uuid']));

        expect($this->controller->index()->getStatusCode())->toBe(422);
    });

    test('index and show expose paged envelopes with revision and completeness', function (): void {
        request()->query->set('limit', '1');

        $index = json_decode($this->controller->index()->getContent(), true);

        expect($index)->toHaveKeys(['data', 'next_cursor', 'has_more', 'complete', 'total', 'revision'])
            ->and($index['revision'])->toBeString()->not->toBe('')
            ->and($index['total'])->toBeInt();

        $show = json_decode($this->controller->show((string) $this->program->getKey())->getContent(), true);

        expect($show)->toHaveKeys(['subjects', 'next_cursor', 'has_more', 'complete', 'subjects_total', 'subjects_complete', 'revision'])
            ->and($show['revision'])->toBeString()->not->toBe('')
            ->and($show['subjects_total'])->toBeInt();

        request()->query->set('cursor', 'not-valid!');

        expect($this->controller->index()->getStatusCode())->toBe(422)
            ->and($this->controller->show((string) $this->program->getKey())->getStatusCode())->toBe(422);
    });
});

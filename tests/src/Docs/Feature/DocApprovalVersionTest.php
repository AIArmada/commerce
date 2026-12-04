<?php

declare(strict_types=1);

use AIArmada\Docs\Data\DocType;
use AIArmada\Docs\Enums\DocApprovalStatus;
use AIArmada\Docs\Features\Approvals\Models\DocApproval;
use AIArmada\Docs\Features\Versioning\Models\DocVersion;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\Draft;

beforeEach(function (): void {
    Doc::query()->delete();
    DocApproval::query()->delete();
    DocVersion::query()->delete();
});

describe('DocApproval', function (): void {
    test('it can create approval request', function (): void {
        $doc = Doc::factory()->create([
            'doc_type' => DocType::Invoice->value,
            'status' => Draft::class,
        ]);

        $approval = DocApproval::create([
            'doc_id' => $doc->id,
            'requested_by' => '01920000-0000-7000-8000-000000000801',
            'assigned_to' => '01920000-0000-7000-8000-000000000802',
            'status' => DocApprovalStatus::Pending,
        ]);

        expect($approval)
            ->toBeInstanceOf(DocApproval::class)
            ->and($approval->doc_id)->toBe($doc->id)
            ->and($approval->status)->toBe(DocApprovalStatus::Pending);
    });

    test('it can approve document', function (): void {
        $doc = Doc::factory()->create();

        $approval = DocApproval::create([
            'doc_id' => $doc->id,
            'requested_by' => '01920000-0000-7000-8000-000000000801',
            'assigned_to' => '01920000-0000-7000-8000-000000000802',
            'status' => DocApprovalStatus::Pending,
        ]);

        $approval->update([
            'status' => DocApprovalStatus::Approved,
            'approved_at' => now(),
            'comments' => 'Looks good',
        ]);

        expect($approval->status)->toBe(DocApprovalStatus::Approved)
            ->and($approval->approved_at)->not->toBeNull()
            ->and($approval->comments)->toBe('Looks good');
    });

    test('it can reject document', function (): void {
        $doc = Doc::factory()->create();

        $approval = DocApproval::create([
            'doc_id' => $doc->id,
            'requested_by' => '01920000-0000-7000-8000-000000000801',
            'assigned_to' => '01920000-0000-7000-8000-000000000802',
            'status' => DocApprovalStatus::Pending,
        ]);

        $approval->update([
            'status' => DocApprovalStatus::Rejected,
            'rejected_at' => now(),
            'comments' => 'Please revise the amounts',
        ]);

        expect($approval->status)->toBe(DocApprovalStatus::Rejected)
            ->and($approval->comments)->toBe('Please revise the amounts');
    });

    test('approval has expiration', function (): void {
        $doc = Doc::factory()->create();

        $approval = DocApproval::create([
            'doc_id' => $doc->id,
            'requested_by' => '01920000-0000-7000-8000-000000000801',
            'assigned_to' => '01920000-0000-7000-8000-000000000802',
            'status' => 'pending',
            'expires_at' => now()->addDays(3),
        ]);

        expect($approval->expires_at)->not->toBeNull()
            ->and($approval->expires_at->isFuture())->toBeTrue();
    });

    test('doc can have multiple approvals', function (): void {
        $doc = Doc::factory()->create();

        DocApproval::create([
            'doc_id' => $doc->id,
            'requested_by' => '01920000-0000-7000-8000-000000000801',
            'assigned_to' => '01920000-0000-7000-8000-000000000802',
            'status' => DocApprovalStatus::Approved,
        ]);

        DocApproval::create([
            'doc_id' => $doc->id,
            'requested_by' => '01920000-0000-7000-8000-000000000801',
            'assigned_to' => '01920000-0000-7000-8000-000000000803',
            'status' => DocApprovalStatus::Pending,
        ]);

        $doc->refresh();

        expect($doc->approvals)->toHaveCount(2);
    });

    test('approval belongs to doc', function (): void {
        $doc = Doc::factory()->create([
            'doc_number' => 'INV-2024-TEST',
        ]);

        $approval = DocApproval::create([
            'doc_id' => $doc->id,
            'requested_by' => '01920000-0000-7000-8000-000000000801',
            'assigned_to' => '01920000-0000-7000-8000-000000000802',
            'status' => DocApprovalStatus::Pending,
        ]);

        expect($approval->doc->doc_number)->toBe('INV-2024-TEST');
    });
});

describe('DocVersion', function (): void {
    test('it can create document version', function (): void {
        $doc = Doc::factory()->create([
            'items' => [['name' => 'Item 1', 'quantity' => 1, 'unit_price_minor' => 100]],
            'total_minor' => 100,
        ]);

        $version = DocVersion::create([
            'doc_id' => $doc->id,
            'version_number' => 1,
            'snapshot' => [
                'items' => $doc->items,
                'total_minor' => $doc->total_minor,
                'status' => $doc->status->getValue(),
            ],
            'changed_by' => '01920000-0000-7000-8000-000000000801',
            'change_summary' => 'Initial version',
        ]);

        expect($version)
            ->toBeInstanceOf(DocVersion::class)
            ->and($version->version_number)->toBe(1)
            ->and($version->snapshot)->toBeArray()
            ->and($version->change_summary)->toBe('Initial version');
    });

    test('versions are incremental', function (): void {
        $doc = Doc::factory()->create();

        DocVersion::create([
            'doc_id' => $doc->id,
            'version_number' => 1,
            'snapshot' => ['status' => 'draft'],
            'changed_by' => '01920000-0000-7000-8000-000000000801',
        ]);

        DocVersion::create([
            'doc_id' => $doc->id,
            'version_number' => 2,
            'snapshot' => ['status' => 'pending'],
            'changed_by' => '01920000-0000-7000-8000-000000000801',
        ]);

        $doc->refresh();

        expect($doc->versions)->toHaveCount(2)
            ->and($doc->versions->first()->version_number)->toBe(1)
            ->and($doc->versions->last()->version_number)->toBe(2);
    });

    test('version stores document snapshot', function (): void {
        $doc = Doc::factory()->create([
            'items' => [
                ['name' => 'Product A', 'quantity' => 2, 'unit_price_minor' => 50],
                ['name' => 'Product B', 'quantity' => 1, 'unit_price_minor' => 100],
            ],
            'subtotal_minor' => 200,
            'total_minor' => 200,
        ]);

        $version = DocVersion::create([
            'doc_id' => $doc->id,
            'version_number' => 1,
            'snapshot' => [
                'items' => $doc->items,
                'subtotal_minor' => $doc->subtotal_minor,
                'total_minor' => $doc->total_minor,
            ],
            'changed_by' => '01920000-0000-7000-8000-000000000801',
        ]);

        expect($version->snapshot['items'])->toHaveCount(2)
            ->and($version->snapshot['total_minor'])->toBe(200);
    });

    test('version belongs to doc', function (): void {
        $doc = Doc::factory()->create([
            'doc_number' => 'QUO-2024-001',
        ]);

        $version = DocVersion::create([
            'doc_id' => $doc->id,
            'version_number' => 1,
            'snapshot' => [],
            'changed_by' => '01920000-0000-7000-8000-000000000801',
        ]);

        expect($version->doc->doc_number)->toBe('QUO-2024-001');
    });

    test('doc cascade deletes versions', function (): void {
        $doc = Doc::factory()->create();

        DocVersion::create([
            'doc_id' => $doc->id,
            'version_number' => 1,
            'snapshot' => [],
            'changed_by' => '01920000-0000-7000-8000-000000000801',
        ]);

        DocVersion::create([
            'doc_id' => $doc->id,
            'version_number' => 2,
            'snapshot' => [],
            'changed_by' => '01920000-0000-7000-8000-000000000801',
        ]);

        $docId = $doc->id;
        $doc->delete();

        expect(DocVersion::where('doc_id', $docId)->count())->toBe(0);
    });
});

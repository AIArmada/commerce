<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\Overdue;
use AIArmada\Docs\States\Paid;
use AIArmada\Docs\States\Pending;
use AIArmada\FilamentDocs\Resources\DocResource;
use AIArmada\FilamentDocs\Resources\DocResource\RelationManagers\ApprovalsRelationManager;
use AIArmada\FilamentDocs\Resources\DocResource\RelationManagers\EmailsRelationManager;
use AIArmada\FilamentDocs\Resources\DocResource\RelationManagers\PaymentsRelationManager;
use AIArmada\FilamentDocs\Resources\DocResource\RelationManagers\StatusHistoriesRelationManager;
use AIArmada\FilamentDocs\Resources\DocResource\RelationManagers\VersionsRelationManager;
use Filament\Support\Icons\Heroicon;

uses(FilamentTestCase::class);

test('doc resource exposes its model, labels, pages and relation managers', function (): void {
    expect(DocResource::getModel())->toBe(Doc::class);
    expect(DocResource::getNavigationIcon())->toBe(Heroicon::OutlinedDocumentText);
    expect(DocResource::getRecordTitleAttribute())->toBe('doc_number');
    expect(DocResource::getNavigationLabel())->toBe('Documents');
    expect(DocResource::getModelLabel())->toBe('Document');
    expect(DocResource::getPluralModelLabel())->toBe('Documents');

    expect(DocResource::getPages())->toHaveKeys(['index', 'create', 'view', 'edit']);
    expect(DocResource::getRelations())->toContain(
        StatusHistoriesRelationManager::class,
        PaymentsRelationManager::class,
        EmailsRelationManager::class,
        VersionsRelationManager::class,
        ApprovalsRelationManager::class,
    );
});

test('doc resource navigation badges count pending and overdue documents', function (): void {
    $createDoc = static function (string $docNumber, string $status): Doc {
        return Doc::query()->create([
            'doc_number' => $docNumber,
            'doc_type' => 'invoice',
            'status' => $status,
            'issue_date' => now(),
            'subtotal_minor' => 100,
            'tax_amount_minor' => 0,
            'discount_amount_minor' => 0,
            'total_minor' => 100,
            'currency' => 'MYR',
            'customer_data' => ['name' => 'Acme Customer'],
            'company_data' => ['name' => 'Commerce Demo'],
            'items' => [['name' => 'Demo Item', 'quantity' => 1, 'unit_price_minor' => 100]],
        ]);
    };

    $createDoc('INV-PENDING-0001', Pending::class);
    $createDoc('INV-OVERDUE-0001', Overdue::class);
    $createDoc('INV-PAID-0001', Paid::class);

    expect(DocResource::getNavigationBadge())->toBe('2');
    expect(DocResource::getNavigationBadgeColor())->toBe('danger');
});

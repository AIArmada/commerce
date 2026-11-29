<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Docs\Data\DocData;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentRecords;
use Illuminate\Database\QueryException;

it('enforces deterministic global document number uniqueness', function (): void {
    OwnerContext::withOwner(null, function (): void {
        app(DocumentRecords::class)->create(DocData::from([
            'doc_number' => 'INV-GLOBAL-DUPLICATE',
            'doc_type' => 'invoice',
        ]));

        expect(fn (): Doc => app(DocumentRecords::class)->create(DocData::from([
            'doc_number' => 'INV-GLOBAL-DUPLICATE',
            'doc_type' => 'invoice',
        ])))->toThrow(InvalidArgumentException::class, 'already in use');

        expect(fn (): Doc => Doc::query()->create([
            'doc_number' => 'INV-GLOBAL-DUPLICATE',
            'doc_type' => 'invoice',
            'status' => 'draft',
            'issue_date' => now(),
            'currency' => 'MYR',
        ]))->toThrow(QueryException::class);
    });
});

it('allows cross-owner number reuse while keeping same-owner numbers unique', function (): void {
    config()->set('docs.owner.enabled', true);
    config()->set('docs.owner.include_global', false);

    $ownerA = User::query()->create([
        'name' => 'Number Owner A',
        'email' => 'number-owner-a@example.test',
        'password' => bcrypt('password'),
    ]);
    $ownerB = User::query()->create([
        'name' => 'Number Owner B',
        'email' => 'number-owner-b@example.test',
        'password' => bcrypt('password'),
    ]);

    $data = DocData::from([
        'doc_number' => 'INV-SHARED-NUMBER',
        'doc_type' => 'invoice',
    ]);

    $docA = OwnerContext::withOwner($ownerA, fn (): Doc => app(DocumentRecords::class)->create($data));
    $docB = OwnerContext::withOwner($ownerB, fn (): Doc => app(DocumentRecords::class)->create($data));

    expect($docA->id)->not->toBe($docB->id)
        ->and($docA->owner_scope)->not->toBe($docB->owner_scope);

    expect(fn (): Doc => OwnerContext::withOwner(
        $ownerA,
        fn (): Doc => app(DocumentRecords::class)->create($data),
    ))->toThrow(InvalidArgumentException::class, 'already in use');
});

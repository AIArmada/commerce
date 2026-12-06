<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Products;

require_once __DIR__ . '/OwnerScopingContractsTest.php';

use AIArmada\Products\Models\AttributeValue;

trait AttributeValueOwnerScopingPestTests
{
    use ProductOwnerScopingContractTests;

    protected function getModelClass(): string
    {
        return AttributeValue::class;
    }
}

uses(AttributeValueOwnerScopingPestTests::class);

it('verifies owner assignment, scopes and cross-tenant isolation', function (): void {
    $this->verifyOwnerReadContract();
});

it('rejects assigning an owner to a persisted global record', function (): void {
    $this->verifyPersistedGlobalCannotBeAssignedOwner();
});

it('rejects removing an owner from a persisted owned record', function (): void {
    $this->verifyPersistedOwnerCannotBeRemoved();
});

it('allows removing an assigned owner from an unsaved model', function (): void {
    $this->verifyUnsavedOwnerCanBeRemoved();
});

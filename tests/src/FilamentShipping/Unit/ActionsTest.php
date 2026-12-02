<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\TestCase;
use AIArmada\FilamentShipping\Actions\ApproveReturnAction;
use AIArmada\FilamentShipping\Actions\CancelShipmentAction;
use AIArmada\FilamentShipping\Actions\PrintLabelAction;
use AIArmada\FilamentShipping\Actions\RejectReturnAction;
use AIArmada\FilamentShipping\Actions\ShipAction;
use AIArmada\FilamentShipping\Actions\SyncTrackingAction;
use AIArmada\Shipping\Features\Shipments\Api\ShipmentOperations;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(TestCase::class);

describe('Actions namespace', function (): void {
    it('has action files in the correct location', function (): void {
        $actionsPath = dirname(__DIR__, 4) . '/packages/filament-shipping/src/Actions';

        expect(file_exists($actionsPath . '/ShipAction.php'))->toBeTrue();
        expect(file_exists($actionsPath . '/PrintLabelAction.php'))->toBeTrue();
        expect(file_exists($actionsPath . '/CancelShipmentAction.php'))->toBeTrue();
        expect(file_exists($actionsPath . '/SyncTrackingAction.php'))->toBeTrue();
        expect(file_exists($actionsPath . '/ApproveReturnAction.php'))->toBeTrue();
        expect(file_exists($actionsPath . '/RejectReturnAction.php'))->toBeTrue();

        expect(file_exists($actionsPath . '/BulkShipAction.php'))->toBeFalse();
        expect(file_exists($actionsPath . '/BulkPrintLabelsAction.php'))->toBeFalse();
        expect(file_exists($actionsPath . '/BulkCancelAction.php'))->toBeFalse();
        expect(file_exists($actionsPath . '/BulkSyncTrackingAction.php'))->toBeFalse();
    });

    it('configures per-record shipment actions', function (): void {
        $actions = [
            ShipAction::make(),
            PrintLabelAction::make(),
            CancelShipmentAction::make(),
            SyncTrackingAction::make(),
        ];

        foreach ($actions as $action) {
            expect($action)->toBeInstanceOf(Action::class);
            expect($action->getName())->not()->toBeNull();
            expect($action->getLabel())->not()->toBeEmpty();
        }
    });

    it('provides bulk action factory on collapsed actions', function (): void {
        $bulkActions = [
            ShipAction::bulkAction(),
            PrintLabelAction::bulkAction(),
            CancelShipmentAction::bulkAction(),
            SyncTrackingAction::bulkAction(),
        ];

        foreach ($bulkActions as $action) {
            expect($action)->toBeInstanceOf(BulkAction::class);
            expect($action->getName())->not()->toBeNull();
            expect($action->getLabel())->not()->toBeEmpty();
        }
    });

    it('configures return authorization actions', function (): void {
        $approve = ApproveReturnAction::make();
        $reject = RejectReturnAction::make();

        expect($approve)->toBeInstanceOf(Action::class);
        expect($reject)->toBeInstanceOf(Action::class);
        expect($approve->getName())->toBe('approve');
        expect($reject->getName())->toBe('reject');
    });
});

it('rejects direct carrier operations for a user lacking shipment permissions', function (string $class): void {
    $this->actingAs(User::factory()->create());
    Gate::before(static fn (): bool => false);
    $shipment = new Shipment;
    $shipment->exists = true;
    $service = Mockery::mock(ShipmentOperations::class);
    $service->shouldNotReceive('ship', 'cancel', 'syncTracking');
    app()->instance(ShipmentOperations::class, $service);

    expect(fn () => ($class::make()->getActionFunction())($shipment))->toThrow(HttpException::class);
})->with([ShipAction::class, CancelShipmentAction::class, SyncTrackingAction::class]);

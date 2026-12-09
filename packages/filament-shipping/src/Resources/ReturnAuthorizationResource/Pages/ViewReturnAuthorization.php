<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Resources\ReturnAuthorizationResource\Pages;

use AIArmada\FilamentShipping\Actions\ApproveReturnAction;
use AIArmada\FilamentShipping\Resources\ReturnAuthorizationResource;
use AIArmada\FilamentShipping\Support\StatusValue;
use AIArmada\Shipping\Features\Returns\Api\PackageReturnWorkflow;
use AIArmada\Shipping\Features\Returns\Api\ReturnsApi;
use Filament\Actions;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Illuminate\Database\Eloquent\Model;

class ViewReturnAuthorization extends ViewRecord
{
    protected static string $resource = ReturnAuthorizationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make()
                ->visible(fn (Model $record): bool => ! app(ReturnsApi::class)->isPackageReturn($record->getAttributes())),
            ApproveReturnAction::make(),
            Action::make('receive_package')
                ->label('Receive and Inspect Package')
                ->authorize(fn (Model $record): bool => auth()->user()?->can('update', $record) ?? false)
                ->visible(fn (Model $record): bool => app(ReturnsApi::class)->isPackageReturn($record->getAttributes()) && app(ReturnsApi::class)->isApprovedStatus(StatusValue::fromRecord($record)))
                ->schema(fn (Model $record): array => [
                    ...collect(app(ReturnsApi::class)->packageReturnItems((string) $record->getKey()))->map(fn ($item): Section => Section::make($item->name)
                        ->schema([
                            TextInput::make("inspection.{$item->id}.quantity")
                                ->label('Quantity received')
                                ->integer()
                                ->minValue(0)
                                ->maxValue($item->quantityApproved)
                                ->required(),
                            Select::make("inspection.{$item->id}.condition")
                                ->options([
                                    'unopened' => 'Unopened',
                                    'opened' => 'Opened / used',
                                    'damaged' => 'Damaged',
                                    'defective' => 'Defective',
                                    'mixed' => 'Mixed sellable and unsellable',
                                ])
                                ->required(),
                            TextInput::make("inspection.{$item->id}.restock_quantity")
                                ->label('Sellable quantity')
                                ->integer()
                                ->minValue(0)
                                ->maxValue($item->quantityApproved)
                                ->helperText('Leave empty to restock all unopened components and zero for other conditions.'),
                        ]))->all(),
                    TextInput::make('location_id')->label('Receiving inventory location ID')->uuid(),
                ])
                ->action(function (Model $record, array $data): void {
                    $inspection = array_map(function (array $result): array {
                        $inspection = [
                            'quantity' => (int) $result['quantity'],
                            'condition' => (string) $result['condition'],
                        ];
                        if (isset($result['restock_quantity'])) {
                            $inspection['restock_quantity'] = (int) $result['restock_quantity'];
                        }

                        return $inspection;
                    }, $data['inspection']);
                    $model = static::getResource()::getModel();
                    $this->record = $model::query()->findOrFail(app(PackageReturnWorkflow::class)->receive((string) $record->getKey(), $inspection, $data['location_id'] ?? null));
                }),
            Action::make('complete_package_return')
                ->label('Complete Package Return')
                ->authorize(fn (Model $record): bool => auth()->user()?->can('update', $record) ?? false)
                ->visible(fn (Model $record): bool => app(ReturnsApi::class)->isPackageReturn($record->getAttributes()) && app(ReturnsApi::class)->isReceivedStatus(StatusValue::fromRecord($record)))
                ->schema([
                    TextInput::make('transaction_id')
                        ->label('Settled refund transaction ID')
                        ->helperText('Leave empty if the refund is already recorded or the unit was free.')
                        ->maxLength(255),
                ])
                ->action(function (Model $record, array $data): void {
                    $model = static::getResource()::getModel();
                    $this->record = $model::query()->findOrFail(app(PackageReturnWorkflow::class)->complete((string) $record->getKey(), ($data['transaction_id'] ?? '') ?: null));
                }),
        ];
    }
}

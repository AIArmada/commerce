---
title: Usage
---

# Usage

## Resources

### Shipment Resource

The shipment resource provides full CRUD operations for shipments.

#### Creating a Shipment

1. Navigate to **Shipping → Shipments**
2. Click **New Shipment**
3. Fill in the form:
   - **Carrier**: Select shipping carrier
   - **Service**: Select service level
   - **Origin Address**: Sender details
   - **Destination Address**: Recipient details
   - **Package Details**: Weight, dimensions
4. Click **Create**

The shipment is created in **Draft** status.

#### Shipping a Shipment

1. Open a shipment in Draft or Pending status
2. Click the **Ship** action button
3. Confirm carrier selection
4. The shipment transitions to **Shipped** status
5. If the carrier supports it, a tracking number and label are generated

#### Tracking Updates

1. Open a shipment
2. Click **Sync Tracking** to fetch latest status
3. View tracking events in the **Events** tab

#### Cancelling a Shipment

1. Open a shipment in Draft or Pending status
2. Click **Cancel**
3. Confirm cancellation
4. Shipment transitions to **Cancelled** status

### Shipping Zone Resource

Manage geographic zones for rate calculation.

#### Creating a Zone

1. Navigate to **Shipping → Shipping Zones**
2. Click **New Shipping Zone**
3. Configure:
   - **Name**: Zone identifier
   - **Type**: Country, State, Postcode, or Radius
   - **Countries**: ISO country codes
   - **States/Postcodes**: Based on type selection
4. Click **Create**

#### Adding Rates

1. Open a shipping zone
2. Go to the **Rates** tab
3. Click **Add Rate**
4. Configure:
   - **Name**: Rate display name
   - **Rate Type**: Flat, Per KG, Per Item, or Percentage
   - **Base Rate**: Base shipping cost
   - **Weight Limits**: Min/max weight range
   - **Delivery Time**: Estimated days
5. Click **Create**

### Return Authorization Resource

Manage return merchandise authorizations (RMAs). RMAs use a state machine with 8 states:

```
Draft → Pending → Approved → Received → Completed
  │        │          │
  │        ├── Rejected     (terminal)
  ├── Cancelled             (terminal)
           └── Expired      (terminal)
```

#### Processing a Return

1. Navigate to **Shipping → Return Authorizations**
2. Open a pending return
3. Review the return details and reason
4. Click **Approve** or **Reject**
5. If approved, the return transitions to Approved status, and a return shipping label can be generated
6. Once items are received, mark as Received; then Complete to finalize

### Returning a package unit

Open its original shipment and choose **Return Package Unit**. After approval, use **Receive and Inspect Package** to record every component's quantity and condition. Select which inspected components go back into sellable stock. Use **Complete Package Return** after the refund settles.

## Pages

### Shipping Dashboard

The dashboard provides an overview of shipping operations:

- **Pending Shipments**: Count awaiting shipping
- **In Transit**: Currently shipping
- **Delivered Today**: Successful deliveries
- **Exceptions**: Issues requiring attention
- **Pending Returns**: RMAs awaiting approval

Access via **Shipping → Dashboard** or configure as the default landing page.

### Fulfillment Queue

Shows orders ready for shipping (requires Orders package):

1. Navigate to **Shipping → Fulfillment Queue**
2. View orders in "Processing" status
3. For each order:
   - Click **Ship**
   - Select carrier
   - Enter tracking number
   - Confirm

Orders older than the configured threshold are highlighted as urgent.

#### Filtering

- **Older than 24h**: Show only old orders
- **Urgent (>48h)**: Show orders needing immediate attention
- **Shipping Method**: Filter by shipping method

### Manifest Page

Review shipments for carrier pickup.

1. Navigate to **Shipping → Manifest**
2. Select date and carrier
3. Mark the shipments as picked up when the carrier collects them

## Actions

### Single Record Actions

Available on individual shipment records:

| Action | Description | Visible When |
|--------|-------------|--------------|
| Ship | Create shipment with carrier | Draft, Pending |
| Cancel | Cancel the shipment | Draft, Pending |
| Print Label | Download shipping label | Has label |
| Sync Tracking | Update tracking from carrier | Has tracking number |

### Bulk Actions

Available on the shipment list:

| Action | Description |
|--------|-------------|
| Bulk Delete | Delete selected shipments |
| Bulk Ship | Submit eligible shipments to their carriers |
| Bulk Cancel | Cancel eligible shipments |
| Bulk Print Label | Open printable label links for eligible shipments |
| Bulk Sync Tracking | Refresh carrier tracking for eligible shipments |

### Using Actions Programmatically

`ShipAction`, `CancelShipmentAction`, `PrintLabelAction`, and
`SyncTrackingAction` are readonly UI factories returning native `Filament\Actions\Action` instances. Wire them up through the table definition using `::make()`; the bulk factories return native `BulkAction` instances:

```php
use AIArmada\FilamentShipping\Actions\ShipAction;
use AIArmada\FilamentShipping\Actions\CancelShipmentAction;
use AIArmada\FilamentShipping\Actions\PrintLabelAction;
use AIArmada\FilamentShipping\Actions\SyncTrackingAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Tables\Table;

// In a resource
public static function table(Table $table): Table
{
    return $table
        ->actions([
            ShipAction::make(),
            CancelShipmentAction::make(),
            PrintLabelAction::make(),
            SyncTrackingAction::make(),
        ])
        ->bulkActions([
            BulkActionGroup::make([
                DeleteBulkAction::make(),
            ]),
        ]);
}
```

### Using Domain Actions from Filament

For programmatic shipping operations outside of table actions, use the domain Actions:

```php
use AIArmada\Shipping\Features\Shipments\Actions\CreateShipment;
use AIArmada\Shipping\Features\Shipments\Actions\ShipShipment;
use AIArmada\Shipping\Features\Shipments\Actions\GenerateLabel;
use AIArmada\Shipping\Data\ShipmentData;

// Inside a Filament action handler
$shipment = CreateShipment::run($shipmentData); // ShipmentData
$result = ShipShipment::run($shipment);
$label = GenerateLabel::run($shipment);
```

## Widgets

### Adding to Dashboard

Widgets are automatically registered. To add to a custom page:

```php
use AIArmada\FilamentShipping\Widgets\ShippingDashboardWidget;
use AIArmada\FilamentShipping\Widgets\PendingShipmentsWidget;

protected function getHeaderWidgets(): array
{
    return [
        ShippingDashboardWidget::class,
        PendingShipmentsWidget::class,
    ];
}
```

### Widget Permissions

Widgets respect the same permissions as resources. Users need `view_any_shipment` permission to see shipping widgets.

## Customization

### Extending Resources

Create your own resource extending the base:

```php
<?php

namespace App\Filament\Resources;

use AIArmada\FilamentShipping\Resources\ShipmentResource as BaseResource;

class ShipmentResource extends BaseResource
{
    // Add custom columns
    public static function table(Table $table): Table
    {
        return parent::table($table)
            ->columns([
                ...parent::table($table)->getColumns(),
                Tables\Columns\TextColumn::make('custom_field'),
            ]);
    }
}
```

### Custom Actions

```php
use Filament\Actions\Action;

Action::make('customShipAction')
    ->label('Special Ship')
    ->icon('heroicon-o-rocket')
    ->action(function (Shipment $record) {
        // Custom shipping logic
    });
```

### Overriding Views

Publish and modify views:

```bash
php artisan vendor:publish --tag=filament-shipping-views
```

Views are published to `resources/views/vendor/filament-shipping/`.

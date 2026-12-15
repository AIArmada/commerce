<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsDomainProducerTestCase;
use AIArmada\Feedback\Data\CreateFeedbackFormData;
use AIArmada\Feedback\Data\SubmitFeedbackResponseData;
use AIArmada\Feedback\Events\FeedbackResponseSubmitted;
use AIArmada\Feedback\Features\Forms\Actions\CreateFeedbackFormAction;
use AIArmada\Feedback\Features\Responses\Actions\SubmitFeedbackResponseAction;
use AIArmada\Feedback\Features\Responses\Models\FeedbackResponse;
use AIArmada\Inventory\Features\Stock\Actions\ReceiveInventory;
use AIArmada\Inventory\Features\Stock\Events\InventoryReceived;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use AIArmada\Products\Actions\CreateProduct;
use AIArmada\Products\Events\ProductCreated;
use AIArmada\Products\Models\Product;
use AIArmada\Promotions\Actions\CreatePromotion;
use AIArmada\Promotions\Events\PromotionCreated;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Shipping\Data\AddressData;
use AIArmada\Shipping\Data\ShipmentData;
use AIArmada\Shipping\Data\TrackingEventData;
use AIArmada\Shipping\Data\TrackingStatus;
use AIArmada\Shipping\Features\Shipments\Actions\CreateShipment;
use AIArmada\Shipping\Features\Shipments\Actions\RecordTrackingEvent;
use AIArmada\Shipping\Features\Shipments\Events\ShipmentDelivered;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use AIArmada\Shipping\Features\Shipments\States\Delivered;
use AIArmada\Shipping\Features\Shipments\States\InTransit;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(SignalsDomainProducerTestCase::class);

it('records actual catalog, promotion and feedback producers without double counting or surviving rollback', function (): void {
    Queue::fake();
    $property = TrackedProperty::query()->create(['name' => 'Domain producers', 'slug' => 'domain-producers']);
    $consent = app(ManageSignalConsent::class);
    $products = app(CreateProduct::class);
    $promotions = app(CreatePromotion::class);
    $forms = app(CreateFeedbackFormAction::class);
    $responses = app(SubmitFeedbackResponseAction::class);
    $form = $forms->execute(new CreateFeedbackFormData(name: 'Signals feedback', status: 'published', visibility: 'public'));

    $produce = function (string $label) use ($products, $promotions, $responses, $form): array {
        return [
            $products->execute(['name' => 'Product ' . $label, 'price' => 1000]),
            $promotions->handle(['name' => 'Promotion ' . $label, 'discount_value' => 10]),
            $responses->execute(new SubmitFeedbackResponseData(formId: $form->id, answers: [], isAnonymous: true)),
        ];
    };

    $produce('without-consent');
    expect(Product::query()->count())->toBe(1)
        ->and(Promotion::query()->count())->toBe(1)
        ->and(FeedbackResponse::query()->count())->toBe(1)
        ->and($property->events()->count())->toBe(0);

    $token = $consent->grant($property->id, 'domain-subject', ['analytics'], CarbonImmutable::now()->addDay());
    request()->attributes->set('signals.consent_token', $token);

    expect(fn () => DB::transaction(function () use ($produce, $property): void {
        $produce('rolled-back');
        expect(SignalInbox::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(3);

        throw new RuntimeException('rollback source and signal');
    }))->toThrow(RuntimeException::class, 'rollback source and signal');

    expect(Product::query()->count())->toBe(1)
        ->and(Promotion::query()->count())->toBe(1)
        ->and(FeedbackResponse::query()->count())->toBe(1)
        ->and($property->events()->count())->toBe(0);

    [$product, $promotion, $response] = $produce('consented');

    app(ProcessSignalInbox::class)->run();

    expect($property->events()->where('event_name', 'product.created')->count())->toBe(1)
        ->and($property->events()->where('event_name', 'promotion.created')->count())->toBe(1)
        ->and($property->events()->where('event_name', 'feedback.response.submitted')->count())->toBe(1);
    event(new ProductCreated($product));
    event(new PromotionCreated($promotion));
    FeedbackResponseSubmitted::dispatch($response->id, $response->feedback_form_id, $response->owner_type, $response->owner_id, $response->submitted_at);

    foreach (['product.created' => $product, 'promotion.created' => $promotion, 'feedback.response.submitted' => $response] as $name => $record) {
        $signal = $property->events()->where('event_name', $name)->sole();
        expect($signal->source_event_id)->toBe(hash('sha256', $record->id))
            ->and($signal->owner_id)->toBe($property->owner_id)
            ->and($signal->owner_type)->toBe($property->owner_type)
            ->and($signal->revenue_minor)->toBe(0)
            ->and($signal->properties)->toBeNull();
    }

    $consent->withdraw($property->id, 'domain-subject');
    $produce('withdrawn');
    expect(Product::query()->count())->toBe(3)
        ->and(Promotion::query()->count())->toBe(3)
        ->and(FeedbackResponse::query()->count())->toBe(3)
        ->and($property->events()->count())->toBe(3);
});

it('records real committed stock receipts exactly once with explicit consent', function (): void {
    Queue::fake();
    $property = TrackedProperty::query()->create(['name' => 'Inventory producer', 'slug' => 'inventory-producer']);
    $product = app(CreateProduct::class)->execute(['name' => 'Tracked stock', 'price' => 1000]);
    $location = InventoryLocation::factory()->create(['name' => 'Signals warehouse', 'code' => 'SIG-STOCK']);
    $receive = app(ReceiveInventory::class);
    $consent = app(ManageSignalConsent::class);

    $receive->handle($product, $location->id, 10);
    expect(InventoryMovement::query()->count())->toBe(1)
        ->and(InventoryLevel::query()->sole()->quantity_on_hand)->toBe(10)
        ->and($property->events()->count())->toBe(0);

    request()->attributes->set('signals.consent_token', $consent->grant($property->id, 'stock-subject', ['analytics'], CarbonImmutable::now()->addDay()));

    expect(fn () => DB::transaction(function () use ($receive, $product, $location, $property): void {
        $receive->handle($product, $location->id, 5);
        expect($property->events()->where('event_name', 'inventory.received')->count())->toBe(0);

        throw new RuntimeException('rollback inventory receipt and signal');
    }))->toThrow(RuntimeException::class, 'rollback inventory receipt and signal');
    expect(InventoryMovement::query()->count())->toBe(1)
        ->and(InventoryLevel::query()->sole()->quantity_on_hand)->toBe(10)
        ->and($property->events()->count())->toBe(0);

    $movement = $receive->handle($product, $location->id, 3);

    app(ProcessSignalInbox::class)->run();

    expect($property->events()->where('event_name', 'inventory.received')->count())->toBe(1);
    event(new InventoryReceived($product, InventoryLevel::query()->sole(), $movement));
    $signal = $property->events()->where('event_name', 'inventory.received')->sole();
    expect($signal->source_event_id)->toBe(hash('sha256', $movement->id))
        ->and($signal->owner_id)->toBe($property->owner_id)
        ->and($signal->owner_type)->toBe($property->owner_type)
        ->and($signal->revenue_minor)->toBe(0)
        ->and($signal->properties)->toBeNull()
        ->and(InventoryLevel::query()->sole()->quantity_on_hand)->toBe(13);

    $consent->withdraw($property->id, 'stock-subject');
    $receive->handle($product, $location->id, 2);
    expect(InventoryMovement::query()->count())->toBe(3)
        ->and(InventoryLevel::query()->sole()->quantity_on_hand)->toBe(15)
        ->and($property->events()->count())->toBe(1);
});

it('records actual delivery transitions once without persisting recipient data or surviving rollback', function (): void {
    Queue::fake();
    $property = TrackedProperty::query()->create(['name' => 'Shipping producer', 'slug' => 'shipping-producer']);
    $create = static function (string $reference): Shipment {
        $address = AddressData::from(['name' => 'Fixture recipient', 'phone' => '+60123456789', 'line1' => '1 Test Street', 'postcode' => '50000', 'country' => 'MY']);
        $shipment = CreateShipment::run(ShipmentData::from([
            'reference' => $reference,
            'carrierCode' => 'manual',
            'serviceCode' => 'standard',
            'origin' => $address,
            'destination' => $address,
        ]));
        $shipment->forceFill(['status' => InTransit::class])->saveQuietly();

        return $shipment->refresh();
    };
    $deliver = static fn (Shipment $shipment) => RecordTrackingEvent::run($shipment, new TrackingEventData(
        code: 'delivered',
        description: 'Delivered',
        timestamp: CarbonImmutable::now()->startOfSecond(),
        normalizedStatus: TrackingStatus::Delivered,
    ));
    $unconsented = $create('SIG-SHIP-NO-CONSENT');
    $consented = $create('SIG-SHIP-CONSENT');
    $withdrawn = $create('SIG-SHIP-WITHDRAWN');
    $deliver($unconsented);
    expect($unconsented->fresh()->status->equals(Delivered::class))->toBeTrue()
        ->and($property->events()->count())->toBe(0);

    $consent = app(ManageSignalConsent::class);
    request()->attributes->set('signals.consent_token', $consent->grant($property->id, 'delivery-subject', ['analytics'], CarbonImmutable::now()->addDay()));

    expect(fn () => DB::transaction(function () use ($deliver, $consented, $property): void {
        $deliver($consented);
        expect($consented->fresh()->status->equals(Delivered::class))->toBeTrue()
            ->and(SignalInbox::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(1);

        throw new RuntimeException('rollback delivery and signal');
    }))->toThrow(RuntimeException::class, 'rollback delivery and signal');
    expect($consented->fresh()->status->equals(InTransit::class))->toBeTrue()
        ->and($consented->events()->count())->toBe(0)
        ->and($property->events()->count())->toBe(0);

    $deliver($consented);
    event(new ShipmentDelivered($consented->fresh()));

    app(ProcessSignalInbox::class)->run();

    $signal = $property->events()->where('event_name', 'shipment.delivered')->sole();
    expect($signal->source_event_id)->toBe(hash('sha256', $consented->id))
        ->and($signal->owner_id)->toBe($property->owner_id)
        ->and($signal->owner_type)->toBe($property->owner_type)
        ->and($signal->revenue_minor)->toBe(0)
        ->and($signal->properties)->toBeNull();

    $consent->withdraw($property->id, 'delivery-subject');
    $deliver($withdrawn);
    expect($withdrawn->fresh()->status->equals(Delivered::class))->toBeTrue()
        ->and($property->events()->count())->toBe(1);
});

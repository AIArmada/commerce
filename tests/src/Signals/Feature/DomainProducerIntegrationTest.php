<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsDomainProducerTestCase;
use AIArmada\Feedback\Data\CreateFeedbackFormData;
use AIArmada\Feedback\Data\SubmitFeedbackResponseData;
use AIArmada\Feedback\Events\FeedbackResponseSubmitted;
use AIArmada\Feedback\Features\Forms\Actions\CreateFeedbackFormAction;
use AIArmada\Feedback\Features\Responses\Actions\SubmitFeedbackResponseAction;
use AIArmada\Feedback\Features\Responses\Models\FeedbackResponse;
use AIArmada\Products\Actions\CreateProduct;
use AIArmada\Products\Events\ProductCreated;
use AIArmada\Products\Models\Product;
use AIArmada\Promotions\Actions\CreatePromotion;
use AIArmada\Promotions\Events\PromotionCreated;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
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
        expect($property->events()->count())->toBe(3);

        throw new RuntimeException('rollback source and signal');
    }))->toThrow(RuntimeException::class, 'rollback source and signal');

    expect(Product::query()->count())->toBe(1)
        ->and(Promotion::query()->count())->toBe(1)
        ->and(FeedbackResponse::query()->count())->toBe(1)
        ->and($property->events()->count())->toBe(0);

    [$product, $promotion, $response] = $produce('consented');
    event(new ProductCreated($product));
    event(new PromotionCreated($promotion));
    FeedbackResponseSubmitted::dispatch($response->id, $response->feedback_form_id, $response->owner_type, $response->owner_id);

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

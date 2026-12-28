<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Feedback\Data\CreateFeedbackFormData;
use AIArmada\Feedback\Enums\FeedbackResponseStatus;
use AIArmada\Feedback\Enums\FeedbackTestimonialStatus;
use AIArmada\Feedback\Events\FeedbackTestimonialApproved;
use AIArmada\Feedback\Events\FeedbackTestimonialHidden;
use AIArmada\Feedback\Events\FeedbackTestimonialPublished;
use AIArmada\Feedback\Events\FeedbackTestimonialRejected;
use AIArmada\Feedback\Features\Forms\Actions\CreateFeedbackFormAction;
use AIArmada\Feedback\Features\Forms\Actions\SaveFeedbackFormStructureAction;
use AIArmada\Feedback\Features\Responses\Actions\MarkFeedbackResponseAsSpamAction;
use AIArmada\Feedback\Features\Responses\Actions\RejectFeedbackResponseAction;
use AIArmada\Feedback\Features\Responses\Models\FeedbackResponse;
use AIArmada\Feedback\Features\Testimonials\Actions\ApproveFeedbackTestimonialAction;
use AIArmada\Feedback\Features\Testimonials\Actions\HideFeedbackTestimonialAction;
use AIArmada\Feedback\Features\Testimonials\Actions\PublishFeedbackTestimonialAction;
use AIArmada\Feedback\Features\Testimonials\Actions\RecordTestimonialPermissionAction;
use AIArmada\Feedback\Features\Testimonials\Actions\RejectFeedbackTestimonialAction;
use AIArmada\Feedback\Features\Testimonials\Api\ExtractsTestimonials;
use AIArmada\Feedback\Features\Testimonials\Models\FeedbackTestimonial;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;

it('requires approval and permission before a testimonial is public', function (): void {
    $testimonial = FeedbackTestimonial::query()->create([
        'quote' => 'A useful quote',
        'status' => 'pending',
    ]);

    expect(fn () => app(PublishFeedbackTestimonialAction::class)->execute($testimonial))
        ->toThrow(RuntimeException::class, 'Only approved');

    $approved = app(ApproveFeedbackTestimonialAction::class)->execute($testimonial);

    expect($approved->status->value)->toBe('approved')
        ->and($approved->approved_at)->not->toBeNull()
        ->and(FeedbackTestimonial::published()->count())->toBe(0)
        ->and(fn () => app(PublishFeedbackTestimonialAction::class)->execute($approved))
        ->toThrow(RuntimeException::class, 'Permission');

    $permission = app(RecordTestimonialPermissionAction::class);
    $given = $permission->execute($approved)->permission_given_at;
    $this->travel(1)->minute();
    expect($permission->execute($approved)->permission_given_at->equalTo($given))->toBeTrue();
    $published = app(PublishFeedbackTestimonialAction::class)->execute($approved);

    expect($published->status->value)->toBe('published')
        ->and($published->published_at)->not->toBeNull()
        ->and(FeedbackTestimonial::published()->pluck('id')->all())->toContain($published->id);
});

it('blocks testimonial lifecycle writes from another owner', function (): void {
    $otherOwner = User::query()->create([
        'name' => 'Other Testimonial Owner',
        'email' => 'testimonial-owner-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);
    $testimonial = OwnerContext::withOwner($otherOwner, fn (): FeedbackTestimonial => FeedbackTestimonial::query()->create([
        'quote' => 'Private quote',
        'status' => 'pending',
    ]));

    expect(fn () => app(ApproveFeedbackTestimonialAction::class)->execute($testimonial))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(RecordTestimonialPermissionAction::class)->execute($testimonial))
        ->toThrow(AuthorizationException::class);
});

it('rejects linked testimonials when the source response is rejected or marked spam', function (): void {
    $form = app(CreateFeedbackFormAction::class)->execute(new CreateFeedbackFormData(
        name: 'Moderated Testimonial Source',
        purpose: 'testimonial_collection',
        status: 'published',
        visibility: 'public',
    ));
    $rejectedSource = FeedbackResponse::query()->create([
        'feedback_form_id' => $form->id,
        'status' => FeedbackResponseStatus::Submitted,
        'is_anonymous' => true,
    ]);
    $spamSource = FeedbackResponse::query()->create([
        'feedback_form_id' => $form->id,
        'status' => FeedbackResponseStatus::Submitted,
        'is_anonymous' => true,
    ]);
    $rejectedTestimonial = FeedbackTestimonial::query()->create([
        'feedback_response_id' => $rejectedSource->id,
        'quote' => 'Rejected source quote',
        'status' => 'pending',
    ]);
    $spamTestimonial = FeedbackTestimonial::query()->create([
        'feedback_response_id' => $spamSource->id,
        'quote' => 'Spam source quote',
        'status' => 'pending',
    ]);

    app(RejectFeedbackResponseAction::class)->execute($rejectedSource);
    app(MarkFeedbackResponseAsSpamAction::class)->execute($spamSource);

    expect($rejectedTestimonial->fresh()->status)->toBe(FeedbackTestimonialStatus::Rejected)
        ->and($spamTestimonial->fresh()->status)->toBe(FeedbackTestimonialStatus::Rejected);
});

it('excludes published testimonials whose source response was rejected', function (): void {
    $response = FeedbackResponse::query()->create([
        'feedback_form_id' => app(CreateFeedbackFormAction::class)->execute(new CreateFeedbackFormData(
            name: 'Rejected Publication Source',
            status: 'published',
            visibility: 'public',
        ))->id,
        'status' => FeedbackResponseStatus::Rejected,
        'is_anonymous' => true,
    ]);
    $testimonial = FeedbackTestimonial::query()->create([
        'feedback_response_id' => $response->id,
        'quote' => 'Should not be published',
        'status' => 'published',
        'published_at' => CarbonImmutable::now(),
        'permission_given_at' => CarbonImmutable::now(),
    ]);

    expect(FeedbackTestimonial::published()->whereKey($testimonial->id)->exists())->toBeFalse();
});

it('extracts only completed responses and never duplicates a testimonial', function (FeedbackResponseStatus $status): void {
    $form = app(CreateFeedbackFormAction::class)->execute(new CreateFeedbackFormData(
        name: 'Testimonial source',
        purpose: 'testimonial_collection',
        status: 'published',
    ));
    $question = app(SaveFeedbackFormStructureAction::class)->saveQuestion($form->id, [
        'key' => 'quote',
        'type' => 'short_text',
        'label' => 'Quote',
    ]);
    $response = FeedbackResponse::query()->create([
        'feedback_form_id' => $form->id,
        'status' => $status,
        'is_anonymous' => true,
    ]);
    $response->answers()->create([
        'feedback_question_id' => $question->id,
        'text_value' => 'Useful feedback',
    ]);
    $extract = app(ExtractsTestimonials::class);
    $id = $extract->execute($response->id);

    if (in_array($status, [FeedbackResponseStatus::Submitted, FeedbackResponseStatus::Reviewed], true)) {
        expect($id)->toBeString()
            ->and($extract->execute($response->id))->toBe($id)
            ->and(FeedbackTestimonial::query()->where('feedback_response_id', $response->id)->count())->toBe(1);
    } else {
        expect($id)->toBeNull()
            ->and(FeedbackTestimonial::query()->where('feedback_response_id', $response->id)->count())->toBe(0);
    }
})->with(FeedbackResponseStatus::cases());

it('does not dispatch testimonial lifecycle events when persistence is cancelled', function (string $action, FeedbackTestimonialStatus $initial, string $event): void {
    $testimonial = FeedbackTestimonial::query()->create([
        'quote' => 'Cancelled testimonial transition',
        'status' => $initial,
        'permission_given_at' => CarbonImmutable::now(),
    ]);
    Event::fake([$event]);
    FeedbackTestimonial::saving(static fn (FeedbackTestimonial $record): ?bool => $record->isDirty('status') ? false : null);

    try {
        expect(fn () => app($action)->execute($testimonial))->toThrow(RuntimeException::class, 'write was cancelled');

        expect($testimonial->fresh()->status)->toBe($initial);
        Event::assertNotDispatched($event);
    } finally {
        FeedbackTestimonial::flushEventListeners();
        FeedbackTestimonial::clearBootedModels();
    }
})->with([
    [ApproveFeedbackTestimonialAction::class, FeedbackTestimonialStatus::Pending, FeedbackTestimonialApproved::class],
    [HideFeedbackTestimonialAction::class, FeedbackTestimonialStatus::Published, FeedbackTestimonialHidden::class],
    [PublishFeedbackTestimonialAction::class, FeedbackTestimonialStatus::Approved, FeedbackTestimonialPublished::class],
    [RejectFeedbackTestimonialAction::class, FeedbackTestimonialStatus::Pending, FeedbackTestimonialRejected::class],
]);

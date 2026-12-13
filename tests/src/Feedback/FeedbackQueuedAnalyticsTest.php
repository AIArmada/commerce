<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Feedback\Data\CreateFeedbackFormData;
use AIArmada\Feedback\Events\FeedbackResponseSubmitted;
use AIArmada\Feedback\Features\Analytics\Actions\RecalculateFeedbackFormAnalyticsAction;
use AIArmada\Feedback\Features\Analytics\EntryPoints\Jobs\RecalculateFeedbackFormAnalyticsJob;
use AIArmada\Feedback\Features\Analytics\Models\FeedbackFormAnalytics;
use AIArmada\Feedback\Features\Forms\Actions\CreateFeedbackFormAction;
use AIArmada\Feedback\Features\Forms\Models\FeedbackForm;
use AIArmada\Feedback\Features\Responses\Models\FeedbackResponse;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

it('recalculates stale form analytics through an owner-scoped worker', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Feedback Analytics Owner A',
        'email' => 'feedback-analytics-a-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);
    $ownerB = User::query()->create([
        'name' => 'Feedback Analytics Owner B',
        'email' => 'feedback-analytics-b-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $form = OwnerContext::withOwner($ownerA, fn (): FeedbackForm => app(CreateFeedbackFormAction::class)->execute(
        new CreateFeedbackFormData(name: 'Queued analytics'),
    ));

    $response = OwnerContext::withOwner($ownerA, fn (): FeedbackResponse => FeedbackResponse::create([
        'feedback_form_id' => $form->id,
        'status' => 'submitted',
        'is_anonymous' => true,
        'score' => 5,
        'max_score' => 5,
    ]));

    (new RecalculateFeedbackFormAnalyticsJob($form->id, $form->owner_type, $form->owner_id, $form->owner_type === null && $form->owner_id === null))->handle();

    $aggregate = OwnerContext::withOwner($ownerA, fn (): FeedbackFormAnalytics => FeedbackFormAnalytics::query()->firstOrFail());
    expect($aggregate->owner_type)->toBe($ownerA->getMorphClass())
        ->and((string) $aggregate->owner_id)->toBe((string) $ownerA->getKey())
        ->and($aggregate->total_responses)->toBe(1)
        ->and($aggregate->average_score)->toBe('5.00');

    DB::table((new FeedbackResponse)->getTable())
        ->where('id', $response->id)
        ->update(['score' => 3]);

    $stale = OwnerContext::withOwner($ownerA, fn (): FeedbackFormAnalytics => FeedbackFormAnalytics::query()->firstOrFail());
    expect($stale->average_score)->toBe('5.00');

    (new RecalculateFeedbackFormAnalyticsJob($form->id, $form->owner_type, $form->owner_id, $form->owner_type === null && $form->owner_id === null))->handle();

    $fresh = OwnerContext::withOwner($ownerA, fn (): FeedbackFormAnalytics => FeedbackFormAnalytics::query()->firstOrFail());
    expect($fresh->average_score)->toBe('3.00');

    expect(OwnerContext::withOwner($ownerB, fn (): bool => FeedbackFormAnalytics::query()
        ->where('feedback_form_id', $form->id)
        ->exists()))->toBeFalse();

    expect(fn () => OwnerContext::withOwner($ownerB, fn () => app(RecalculateFeedbackFormAnalyticsAction::class)->execute($form->id)))
        ->toThrow(AuthorizationException::class);
});

it('keeps persisted analytics owner tuples immutable', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Feedback Immutable Owner A',
        'email' => 'feedback-immutable-a-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);
    $ownerB = User::query()->create([
        'name' => 'Feedback Immutable Owner B',
        'email' => 'feedback-immutable-b-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $form = OwnerContext::withOwner($ownerA, fn (): FeedbackForm => app(CreateFeedbackFormAction::class)->execute(
        new CreateFeedbackFormData(name: 'Immutable analytics'),
    ));
    OwnerContext::withOwner($ownerA, fn () => app(RecalculateFeedbackFormAnalyticsAction::class)->execute($form->id));

    $aggregate = OwnerContext::withOwner($ownerA, fn (): FeedbackFormAnalytics => FeedbackFormAnalytics::query()->firstOrFail());
    $aggregate->assignOwner($ownerB);

    expect(fn () => OwnerContext::withOwner($ownerA, fn () => $aggregate->save()))
        ->toThrow(InvalidArgumentException::class, 'cannot be reassigned');
});

it('queues recalculation with the response owner tuple', function (): void {
    Queue::fake();
    $owner = User::query()->create([
        'name' => 'Feedback Queue Owner',
        'email' => 'feedback-queue-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $form = OwnerContext::withOwner($owner, fn (): FeedbackForm => app(CreateFeedbackFormAction::class)->execute(
        new CreateFeedbackFormData(name: 'Queue listener'),
    ));
    $response = OwnerContext::withOwner($owner, fn (): FeedbackResponse => FeedbackResponse::create([
        'feedback_form_id' => $form->id,
        'status' => 'submitted',
        'is_anonymous' => true,
    ]));

    event(new FeedbackResponseSubmitted($response->id, $response->feedback_form_id, $response->owner_type, $response->owner_id, CarbonImmutable::now()));

    Queue::assertPushed(RecalculateFeedbackFormAnalyticsJob::class, function (RecalculateFeedbackFormAnalyticsJob $job) use ($form, $owner): bool {
        return $job->formId === $form->id
            && $job->ownerType === $owner->getMorphClass()
            && (string) $job->ownerId === (string) $owner->getKey()
            && $job->ownerIsGlobal === false;
    });
});

it('releases analytics job uniqueness before processing so subsequent changes can enqueue another refresh', function (): void {
    $job = new RecalculateFeedbackFormAnalyticsJob('form-id', null, null, true);

    expect($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class);
});

it('does not enqueue analytics for rolled back response changes', function (): void {
    Queue::fake();

    DB::beginTransaction();

    try {
        event(new FeedbackResponseSubmitted('response-id', 'form-id', null, null, CarbonImmutable::now()));

        Queue::assertNothingPushed();
    } finally {
        DB::rollBack();
    }

    Queue::assertNothingPushed();
});

it('enqueues analytics only after response changes commit', function (): void {
    Queue::fake();

    DB::transaction(function (): void {
        event(new FeedbackResponseSubmitted('response-id', 'form-id', null, null, CarbonImmutable::now()));

        Queue::assertNothingPushed();
    });

    Queue::assertPushed(RecalculateFeedbackFormAnalyticsJob::class, 1);
});

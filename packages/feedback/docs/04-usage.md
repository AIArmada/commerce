---
title: Usage
---

# Usage

## Create a form

```php
use AIArmada\Feedback\Features\Forms\Actions\CreateFeedbackFormAction;
use AIArmada\Feedback\Data\CreateFeedbackFormData;
use AIArmada\CommerceSupport\Support\OwnerContext;

$form = OwnerContext::withOwner($tenant, fn () =>
    app(CreateFeedbackFormAction::class)->execute(
        new CreateFeedbackFormData(
            name: 'Post-Event Feedback',
            purpose: 'post_event_feedback',
        )
    )
);
```

## Create from template

```php
use AIArmada\Feedback\Features\Forms\Actions\CreateFeedbackFormFromTemplateAction;

$template = FeedbackTemplate::where('slug', 'post-event-feedback')->first();
$form = app(CreateFeedbackFormFromTemplateAction::class)->execute($template, [
    'subject_type' => $event->getMorphClass(),
    'subject_id' => $event->getKey(),
]);
```

## Attach to an event

Use the `ReceivesFeedback` trait on your model:

```php
use AIArmada\Feedback\Traits\ReceivesFeedback;

class Event extends Model
{
    use ReceivesFeedback;
}

$event->feedbackFormIds(); // list of UUIDs
$formId = $event->createFeedbackFormFromTemplate('post-event-feedback'); // string UUID
// Use $formId with feature actions and queries.
```

## Add questions and sections

```php
use AIArmada\Feedback\Features\Forms\Actions\SaveFeedbackFormStructureAction;

app(SaveFeedbackFormStructureAction::class)->saveQuestion(
    formId: $form->id,
    data: [
        'key' => 'overall_rating',
        'type' => 'rating',
        'label' => 'Overall rating',
        'is_required' => true,
        'settings' => ['min' => 1, 'max' => 5],
    ],
);
```

## Publish form

```php
use AIArmada\Feedback\Features\Forms\Actions\PublishFeedbackFormAction;

app(PublishFeedbackFormAction::class)->execute($form);
```

## Send invitation

```php
use AIArmada\Feedback\Features\Invitations\Actions\SendFeedbackInvitationAction;

$result = app(SendFeedbackInvitationAction::class)->execute(
    formId: $form->id,
    email: 'user@example.com',
);

$url = $result['url']; // Send this to the user
```

The raw invitation token is only available when the invitation is created. Store or
send the returned URL immediately; only its hash is persisted. Sending an
invitation marks it `sent` (with `sent_at`) and dispatches
`FeedbackInvitationSent` in addition to `FeedbackInvitationCreated`. Both events expose `invitationId`, `ownerType`, and `ownerId`, never the invitation model or token hash.

### Reading invitation status

`status` is only rewritten when something explicitly transitions it, so a past-due
invitation can still read as `pending` or `sent`. Derive the truth from the date instead:

```php
$invitation->effective_status; // AIArmada\Feedback\Enums\FeedbackInvitationStatus
$invitation->isExpired();       // bool — expires_at has passed
```

`effective_status` returns `Expired` when `isExpired()` is true and the stored status is not
already `Submitted`, `Cancelled`, or `Expired`. Use it for anything user-facing — there is no
scheduled sweep to keep the column honest. `isExpired()` is the same date check the token
resolver and the submission guard use.

## Invitation URL route

This package generates invitation URLs (`/{prefix}/invitations/{token}`, prefix
from `feedback.http.route_prefix`) but ships no HTTP routes. The consuming app
must define a route matching that shape whose handler resolves the raw token and
renders the form:

```php
use AIArmada\Feedback\Features\Invitations\Actions\ResolveFeedbackInvitationTokenAction;
use Illuminate\Support\Facades\Route;

Route::get('/feedback/invitations/{token}', function (string $token) {
    $invitation = app(ResolveFeedbackInvitationTokenAction::class)->execute($token);

    return view('feedback.invitation', ['invitation' => $invitation]);
});
```

## Submit response

```php
use AIArmada\Feedback\Features\Responses\Actions\SubmitFeedbackResponseAction;
use AIArmada\Feedback\Data\SubmitFeedbackResponseData;
use AIArmada\Feedback\Data\SubmittedAnswerData;

$response = app(SubmitFeedbackResponseAction::class)->execute(
    new SubmitFeedbackResponseData(
        formId: $form->id,
        answers: [
            new SubmittedAnswerData(
                questionId: $question->id,
                questionKey: 'overall_rating',
                value: 5,
            ),
        ],
    )
);
```

When the form enables one response per respondent, repeating the same submission
returns the existing submitted (or reviewed) response. Rejected and spam
responses do not block the respondent from submitting again.

HTTP callers must bind `respondentType`/`respondentId` to the authenticated
user; the package verifies that the respondent exists and is owner-visible, and
optionally enforces `feedback.security.respondent_allowlist`, but it cannot
prove the caller is that user.

Starting the same response again while it is still a draft returns that draft.
When one-response mode is disabled, the draft is reused until submission and
later submissions create additional submitted responses.

## Anonymous response

```php
$response = app(SubmitFeedbackResponseAction::class)->execute(
    new SubmitFeedbackResponseData(
        formId: $form->id,
        answers: [...],
        isAnonymous: true,
    )
);
```

## NPS / CSAT

**Breaking change** — Form, dashboard and subject metrics count individual answers to the corresponding NPS or CSAT question type. Each matching answer from a submitted or reviewed response counts once. A metric without matching answers returns a null score. Explicit question keys still select the requested question.

```php
use AIArmada\Feedback\Features\Analytics\Queries\FeedbackAnalyticsQuery;


$nps = app(FeedbackAnalyticsQuery::class)->nps($form->id);
$csat = app(FeedbackAnalyticsQuery::class)->csat($form->id);

// Per-question aggregates run over that question's answer scores.
$npsForQuestion = app(FeedbackAnalyticsQuery::class)->nps($form->id, 'recommendation');
```

`FeedbackAnalyticsQuery::nps($form->id, $questionKey)` and `csat($form->id,
$questionKey)` return the calculated result objects directly.

## Testimonials

Record permission only after receiving the respondent’s consent to publish the quote. Approval alone does not grant permission. Repeating the permission action preserves the original timestamp.

```php
use AIArmada\Feedback\Features\Testimonials\Actions\ApproveFeedbackTestimonialAction;
use AIArmada\Feedback\Features\Testimonials\Actions\PublishFeedbackTestimonialAction;
use AIArmada\Feedback\Features\Testimonials\Actions\RecordTestimonialPermissionAction;

app(RecordTestimonialPermissionAction::class)->execute($testimonial);
app(ApproveFeedbackTestimonialAction::class)->execute($testimonial);
app(PublishFeedbackTestimonialAction::class)->execute($testimonial);
```

## Listening to domain events

```php
use AIArmada\Feedback\Events\FeedbackResponseSubmitted;

Event::listen(FeedbackResponseSubmitted::class, function ($event) {
    // Use $event->responseId and $event->formId to identify the submission.
});
```

## Form structure path

`SaveFeedbackFormStructureAction` is the single owner-guarded structure path (`saveSection` / `saveQuestion` / `saveOption`, each via `OwnerWriteGuard::findOrFailForOwner`). Pass the parent id every time so cross-form attaches fail fast:

```php
use AIArmada\Feedback\Features\Forms\Actions\SaveFeedbackFormStructureAction;

app(SaveFeedbackFormStructureAction::class)->saveSection(formId: $form->id, data: ['title' => 'Basics']);
app(SaveFeedbackFormStructureAction::class)->saveOption(questionId: $question->id, data: ['label' => 'Yes', 'value' => 'yes']);
```

Question keys are unique per form (enforced in code and by a unique index), and
unknown or disabled question types (e.g. `file_upload`, `signature`) are
rejected. Choice answers are validated against the question's defined options.

## Expired invitations

Expiry is derived from `expires_at`, not from the stored `status`. `isExpired()`
is the authority, and `effective_status` reports what a reader should see, so a
past-due invitation reads as `expired` in the admin list and status filter
without any sweep having written the transition. `FeedbackSubmissionGuard` and
`ResolveFeedbackInvitationTokenAction` both refuse a past-due invitation on the
date and write the `expired` status as they do so.

There is no sweep command. To normalise rows for reporting, iterate inside an
explicit owner scope:

```php
use AIArmada\Feedback\Enums\FeedbackInvitationStatus;
use AIArmada\Feedback\Features\Invitations\Models\FeedbackInvitation;

FeedbackInvitation::query()
    ->whereNotIn('status', [
        FeedbackInvitationStatus::Submitted->value,
        FeedbackInvitationStatus::Cancelled->value,
        FeedbackInvitationStatus::Expired->value,
    ])
    ->whereNotNull('expires_at')
    ->where('expires_at', '<=', now())
    ->get()
    ->each(fn (FeedbackInvitation $invitation) => $invitation->forceFill([
        'status' => FeedbackInvitationStatus::Expired,
    ])->save());
```

## Invitation tokens

`SendFeedbackInvitationAction` mints `bin2hex(random_bytes(32))` and persists only `hash('sha256', $rawToken)`. Resolve via `ResolveFeedbackInvitationTokenAction`, which does the hashed lookup plus expiry, single-use (`submitted` rejects reuse), and rate-limit (`feedback.security.invitation_rate_limit`):

```php
use AIArmada\Feedback\Features\Invitations\Actions\ResolveFeedbackInvitationTokenAction;

$invitation = app(ResolveFeedbackInvitationTokenAction::class)->execute($rawToken);
```

## Analytics aggregates

`summaryForForm()` reads the `feedback_form_analytics` aggregate row and falls back to live calculation. The dashboard is owner-keyed via `OwnerCache::remember(..., config('feedback.analytics.dashboard_cache_ttl', 30))`, and submissions queue `RecalculateFeedbackFormAnalyticsJob` with the response event's form ID and owner tuple to refresh the aggregate:

```php
use AIArmada\Feedback\Features\Analytics\Queries\FeedbackAnalyticsQuery;

$data = app(FeedbackAnalyticsQuery::class)->summaryForForm($form->id);
$dashboard = app(FeedbackAnalyticsQuery::class)->dashboard();
```

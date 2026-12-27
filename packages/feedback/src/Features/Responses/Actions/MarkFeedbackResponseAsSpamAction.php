<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Responses\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Feedback\Enums\FeedbackResponseStatus;
use AIArmada\Feedback\Events\FeedbackResponseMarkedSpam;
use AIArmada\Feedback\Features\Responses\Models\FeedbackResponse;
use AIArmada\Feedback\Features\Testimonials\Actions\RejectFeedbackTestimonialAction;
use AIArmada\Feedback\Features\Testimonials\Models\FeedbackTestimonial;
use Carbon\CarbonImmutable;
use RuntimeException;

final readonly class MarkFeedbackResponseAsSpamAction
{
    public function __construct(private RejectFeedbackTestimonialAction $rejectTestimonial) {}

    public function execute(FeedbackResponse $response): FeedbackResponse
    {
        return $response->getConnection()->transaction(function () use ($response): FeedbackResponse {
            if (FeedbackResponse::ownerScopeConfig()->enabled) {
                OwnerWriteGuard::findOrFailForOwner(FeedbackResponse::class, $response->id);
            }

            $response = FeedbackResponse::query()->whereKey($response->id)->lockForUpdate()->firstOrFail();

            if ($response->status === FeedbackResponseStatus::Spam) {
                return $response;
            }

            if (! in_array($response->status, [FeedbackResponseStatus::Submitted, FeedbackResponseStatus::Reviewed], true)) {
                throw new RuntimeException('Only submitted or reviewed feedback responses can be marked as spam.');
            }

            if (! $response->forceFill([
                'status' => FeedbackResponseStatus::Spam,
                'marked_spam_at' => CarbonImmutable::now(),
            ])->save()) {
                throw new RuntimeException('Feedback response spam transition was cancelled.');
            }

            FeedbackTestimonial::query()
                ->where('feedback_response_id', $response->id)
                ->get()
                ->each(fn (FeedbackTestimonial $testimonial) => $this->rejectTestimonial->execute($testimonial));

            FeedbackResponseMarkedSpam::dispatch($response->id, $response->feedback_form_id, $response->owner_type, $response->owner_id);

            return $response;
        });
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Testimonials\Queries;

use AIArmada\Feedback\Data\FeedbackTestimonialData;
use AIArmada\Feedback\Features\Testimonials\Actions\ApproveFeedbackTestimonialAction;
use AIArmada\Feedback\Features\Testimonials\Actions\HideFeedbackTestimonialAction;
use AIArmada\Feedback\Features\Testimonials\Actions\PublishFeedbackTestimonialAction;
use AIArmada\Feedback\Features\Testimonials\Actions\RejectFeedbackTestimonialAction;
use AIArmada\Feedback\Features\Testimonials\Api\TestimonialsApi;
use AIArmada\Feedback\Features\Testimonials\Models\FeedbackTestimonial;

final readonly class EloquentTestimonialsApi implements TestimonialsApi
{
    public function __construct(
        private ApproveFeedbackTestimonialAction $approveTestimonial,
        private RejectFeedbackTestimonialAction $rejectTestimonial,
        private PublishFeedbackTestimonialAction $publishTestimonial,
        private HideFeedbackTestimonialAction $hideTestimonial,
    ) {}

    public function testimonialModelClass(): string
    {
        return FeedbackTestimonial::class;
    }

    public function approveTestimonial(string $testimonialId): FeedbackTestimonialData
    {
        return $this->testimonialData($this->approveTestimonial->execute($this->testimonial($testimonialId)));
    }

    public function rejectTestimonial(string $testimonialId): FeedbackTestimonialData
    {
        return $this->testimonialData($this->rejectTestimonial->execute($this->testimonial($testimonialId)));
    }

    public function publishTestimonial(string $testimonialId): FeedbackTestimonialData
    {
        return $this->testimonialData($this->publishTestimonial->execute($this->testimonial($testimonialId)));
    }

    public function hideTestimonial(string $testimonialId): FeedbackTestimonialData
    {
        return $this->testimonialData($this->hideTestimonial->execute($this->testimonial($testimonialId)));
    }

    private function testimonial(string $testimonialId): FeedbackTestimonial
    {
        return FeedbackTestimonial::query()->findOrFail($testimonialId);
    }

    private function testimonialData(FeedbackTestimonial $testimonial): FeedbackTestimonialData
    {
        return new FeedbackTestimonialData(
            id: $testimonial->id,
            status: $testimonial->status->value,
        );
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Testimonials\Api;

use AIArmada\Feedback\Data\FeedbackTestimonialData;

interface TestimonialsApi
{
    public function testimonialModelClass(): string;

    public function approveTestimonial(string $testimonialId): FeedbackTestimonialData;

    public function rejectTestimonial(string $testimonialId): FeedbackTestimonialData;

    public function publishTestimonial(string $testimonialId): FeedbackTestimonialData;

    public function hideTestimonial(string $testimonialId): FeedbackTestimonialData;
}

<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Testimonials\Api;

interface FeedbackTestimonialResourceAccess
{
    public function canViewAny(): bool;
}

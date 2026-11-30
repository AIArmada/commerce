<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Testimonials\Queries;

use AIArmada\FilamentFeedback\Features\Testimonials\Api\FeedbackTestimonialResourceAccess;
use AIArmada\FilamentFeedback\Features\Testimonials\EntryPoints\Filament\Resources\FeedbackTestimonialResource;

final class FeedbackTestimonialResourceAuthorization implements FeedbackTestimonialResourceAccess
{
    public function canViewAny(): bool
    {
        return FeedbackTestimonialResource::canViewAny();
    }
}

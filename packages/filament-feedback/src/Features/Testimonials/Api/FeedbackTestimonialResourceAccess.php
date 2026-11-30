<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Testimonials\Api;

use AIArmada\FilamentFeedback\Features\Testimonials\EntryPoints\Filament\Resources\FeedbackTestimonialResource;

final class FeedbackTestimonialResourceAccess
{
    public static function canViewAny(): bool
    {
        return FeedbackTestimonialResource::canViewAny();
    }
}

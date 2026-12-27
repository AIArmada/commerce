<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Testimonials\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Feedback\Features\Testimonials\Models\FeedbackTestimonial;
use Carbon\CarbonImmutable;
use RuntimeException;

final readonly class RecordTestimonialPermissionAction
{
    public function execute(FeedbackTestimonial $testimonial): FeedbackTestimonial
    {
        return $testimonial->getConnection()->transaction(function () use ($testimonial): FeedbackTestimonial {
            if (FeedbackTestimonial::ownerScopeConfig()->enabled) {
                OwnerWriteGuard::findOrFailForOwner(FeedbackTestimonial::class, $testimonial->id);
            }

            $testimonial = FeedbackTestimonial::query()->whereKey($testimonial->id)->lockForUpdate()->firstOrFail();

            if ($testimonial->permission_given_at !== null) {
                return $testimonial;
            }

            $testimonial->permission_given_at = CarbonImmutable::now();

            if (! $testimonial->save()) {
                throw new RuntimeException('The testimonial permission write was cancelled.');
            }

            return $testimonial;
        });
    }
}

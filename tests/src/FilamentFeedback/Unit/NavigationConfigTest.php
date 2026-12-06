<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\FilamentFeedback\Features\Analytics\EntryPoints\Filament\Pages\FeedbackDashboard;
use AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource;
use AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackTemplateResource;
use AIArmada\FilamentFeedback\Features\Invitations\EntryPoints\Filament\Resources\FeedbackInvitationResource;
use AIArmada\FilamentFeedback\Features\Responses\EntryPoints\Filament\Resources\FeedbackResponseResource;
use AIArmada\FilamentFeedback\Features\Testimonials\EntryPoints\Filament\Resources\FeedbackTestimonialResource;

uses(FilamentTestCase::class);

it('reads feedback navigation group from configuration', function (): void {
    config()->set('filament-feedback.navigation.group', 'Customer Voice');

    expect(FeedbackDashboard::getNavigationGroup())->toBe('Customer Voice')
        ->and(FeedbackFormResource::getNavigationGroup())->toBe('Customer Voice')
        ->and(FeedbackInvitationResource::getNavigationGroup())->toBe('Customer Voice')
        ->and(FeedbackResponseResource::getNavigationGroup())->toBe('Customer Voice')
        ->and(FeedbackTemplateResource::getNavigationGroup())->toBe('Customer Voice')
        ->and(FeedbackTestimonialResource::getNavigationGroup())->toBe('Customer Voice');
});

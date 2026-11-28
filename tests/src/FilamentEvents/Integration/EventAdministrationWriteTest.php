<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Actions\ManageEventAction;
use AIArmada\Events\Features\Catalog\Actions\ManageEventTemplateAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

it('protects event creation and edit lifecycle fields', function (): void {
    $owner = User::factory()->create();
    $outsider = User::factory()->create();

    OwnerContext::withOwner($owner, function () use ($owner, $outsider): void {
        $action = app(ManageEventAction::class);
        $data = ['title' => '  Launch   Event ', 'slug' => 'launch-event'];

        expect(fn () => $action->save(null, [...$data, 'status' => 'published'], $owner))->toThrow(ValidationException::class);
        expect(fn () => $action->save(null, [...$data, 'visibility' => null], $owner))->toThrow(ValidationException::class);

        $event = $action->save(null, $data, $owner);

        expect($event->title)->toBe('Launch Event')
            ->and($event->status->getValue())->toBe('draft');

        expect(fn () => $action->save($event->id, ['title' => 'Unauthorized'], $outsider))->toThrow(AuthorizationException::class);

        $event = $action->save($event->id, ['title' => 'Updated Event', 'status' => 'published', 'owner_id' => $outsider->getKey()], $owner);

        expect($event->title)->toBe('Updated Event')
            ->and($event->status->getValue())->toBe('draft')
            ->and($event->owner_id)->toBe((string) $owner->getKey());
    });
});

it('preserves template payload and type and records publication timestamps', function (): void {
    $owner = User::factory()->create();

    OwnerContext::withOwner($owner, function () use ($owner): void {
        $action = app(ManageEventTemplateAction::class);
        $template = $action->save(null, ['name' => 'Launch', 'template_type' => 'event', 'status' => 'draft'], $owner);
        $template = $action->save($template->id, ['status' => 'published', 'template_type' => 'session', 'payload' => ['forged' => true]], $owner);

        expect($template->template_type)->toBe('event')
            ->and($template->payload)->toBe([])
            ->and($template->published_at)->not->toBeNull();

        $template = $action->save($template->id, ['status' => 'archived'], $owner)->refresh();

        expect($template->archived_at)->not->toBeNull()
            ->and(fn () => $action->save($template->id, ['status' => 'published'], $owner))->toThrow(ValidationException::class)
            ->and($template->fresh()->archived_at->equalTo($template->archived_at))->toBeTrue();
    });
});

it('keeps the initial lifecycle policy to non-terminal event states', function (): void {
    $owner = User::factory()->create();

    OwnerContext::withOwner($owner, function () use ($owner): void {
        $action = app(ManageEventAction::class);

        $pending = $action->save(null, [
            'title' => 'Pending Event',
            'slug' => 'pending-event',
            'status' => 'pending_review',
        ], $owner);

        $scheduled = $action->save(null, [
            'title' => 'Scheduled Event',
            'slug' => 'scheduled-event',
            'status' => 'scheduled',
        ], $owner);

        expect($pending->status->getValue())->toBe('pending_review')
            ->and($pending->last_state_change_at)->not->toBeNull()
            ->and($scheduled->status->getValue())->toBe('scheduled')
            ->and($scheduled->last_state_change_at)->not->toBeNull();

        foreach (['published', 'cancelled', 'archived', 'completed'] as $status) {
            expect(fn () => $action->save(null, [
                'title' => 'Invalid ' . $status,
                'slug' => 'invalid-' . $status,
                'status' => $status,
            ], $owner))->toThrow(ValidationException::class);
        }
    });
});

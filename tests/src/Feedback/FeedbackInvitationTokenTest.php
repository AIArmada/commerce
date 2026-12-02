<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Feedback\Contracts\InvitationUrlGenerator;
use AIArmada\Feedback\Data\CreateFeedbackFormData;
use AIArmada\Feedback\Enums\FeedbackInvitationStatus;
use AIArmada\Feedback\Events\FeedbackInvitationCreated;
use AIArmada\Feedback\Events\FeedbackInvitationOpened;
use AIArmada\Feedback\Features\Forms\Actions\CreateFeedbackFormAction;
use AIArmada\Feedback\Features\Invitations\Actions\ExpireFeedbackInvitationAction;
use AIArmada\Feedback\Features\Invitations\Actions\GenerateFeedbackInvitationUrlAction;
use AIArmada\Feedback\Features\Invitations\Actions\MarkFeedbackInvitationOpenedAction;
use AIArmada\Feedback\Features\Invitations\Actions\ResolveFeedbackInvitationTokenAction;
use AIArmada\Feedback\Features\Invitations\Actions\SendFeedbackInvitationAction;
use AIArmada\Feedback\Features\Invitations\Models\FeedbackInvitation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;

it('resolves a secure invitation token across owner contexts', function (): void {
    $invitationOwner = User::query()->create([
        'name' => 'Invitation Owner',
        'email' => 'invitation-owner-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);
    $otherOwner = User::query()->create([
        'name' => 'Other Invitation Owner',
        'email' => 'other-invitation-owner-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);
    $rawToken = 'secure-raw-token';

    $invitation = OwnerContext::withOwner($invitationOwner, function () use ($rawToken): FeedbackInvitation {
        $form = app(CreateFeedbackFormAction::class)
            ->execute(new CreateFeedbackFormData(name: 'Invitation Form'));

        return FeedbackInvitation::query()->create([
            'feedback_form_id' => $form->id,
            'token_hash' => hash('sha256', $rawToken),
            'status' => 'pending',
        ]);
    });

    $resolved = OwnerContext::withOwner(
        $otherOwner,
        fn (): FeedbackInvitation => app(ResolveFeedbackInvitationTokenAction::class)
            ->execute($rawToken),
    );

    expect($resolved->id)->toBe($invitation->id);
});

it('requires the original raw token when regenerating an invitation url', function (): void {
    $rawToken = 'original-token';
    $form = app(CreateFeedbackFormAction::class)
        ->execute(new CreateFeedbackFormData(name: 'URL Form'));
    $invitation = FeedbackInvitation::query()->create([
        'feedback_form_id' => $form->id,
        'token_hash' => hash('sha256', $rawToken),
        'status' => 'pending',
    ]);

    $url = app(GenerateFeedbackInvitationUrlAction::class)->execute($invitation, $rawToken);

    expect($url)->toEndWith('/feedback/invitations/' . $rawToken)
        ->and(fn () => app(GenerateFeedbackInvitationUrlAction::class)
            ->execute($invitation, 'wrong-token'))
        ->toThrow(InvalidArgumentException::class);
});

it('generates cryptographic tokens and excludes raw tokens from events', function (): void {
    $form = app(CreateFeedbackFormAction::class)
        ->execute(new CreateFeedbackFormData(name: 'Generated Token Form'));
    Event::fake();

    $result = app(SendFeedbackInvitationAction::class)->execute(
        formId: $form->id,
        email: 'recipient@example.com',
    );
    $invitation = $result['invitation'];
    $rawToken = basename(parse_url($result['url'], PHP_URL_PATH));

    expect($rawToken)->toMatch('/^[a-f0-9]{64}$/')
        ->and($invitation->token_hash)->toBe(hash('sha256', $rawToken))
        ->and($invitation->getAttributes())->not->toHaveKey('token')
        ->and($invitation->getAttributes())->not->toContain($rawToken);

    Event::assertDispatched(FeedbackInvitationCreated::class, function (FeedbackInvitationCreated $event) use ($rawToken): bool {
        $attributes = get_object_vars($event);

        return ! array_key_exists('token', $attributes)
            && ! array_key_exists('token_hash', $attributes)
            && ! in_array($rawToken, $attributes, true);
    });
});

it('expires an invitation during token resolution', function (): void {
    $form = app(CreateFeedbackFormAction::class)
        ->execute(new CreateFeedbackFormData(name: 'Expired Token Form'));
    $rawToken = bin2hex(random_bytes(32));
    $invitation = FeedbackInvitation::query()->create([
        'feedback_form_id' => $form->id,
        'token_hash' => hash('sha256', $rawToken),
        'status' => 'pending',
        'expires_at' => CarbonImmutable::now()->subMinute(),
    ]);

    expect(fn () => app(ResolveFeedbackInvitationTokenAction::class)->execute($rawToken))
        ->toThrow(RuntimeException::class, 'expired')
        ->and($invitation->fresh()->status->value)->toBe('expired');
});

it('rejects forged invitation tokens', function (): void {
    expect(fn () => app(ResolveFeedbackInvitationTokenAction::class)
        ->execute(bin2hex(random_bytes(32))))
        ->toThrow(RuntimeException::class, 'Invalid invitation token');
});

it('throttles repeated invitation token attempts', function (): void {
    config()->set('feedback.security.invitation_rate_limit.max_attempts', 1);
    config()->set('feedback.security.invitation_rate_limit.decay_seconds', 60);
    $rawToken = bin2hex(random_bytes(32));

    expect(fn () => app(ResolveFeedbackInvitationTokenAction::class)->execute($rawToken))
        ->toThrow(RuntimeException::class, 'Invalid invitation token');

    expect(fn () => app(ResolveFeedbackInvitationTokenAction::class)->execute($rawToken))
        ->toThrow(RuntimeException::class, 'Too many invitation token attempts');
});

it('preserves terminal invitation states during delayed expiry and opening', function (FeedbackInvitationStatus $status): void {
    $form = app(CreateFeedbackFormAction::class)
        ->execute(new CreateFeedbackFormData(name: 'Terminal Invitation Form'));
    $invitation = FeedbackInvitation::query()->create([
        'feedback_form_id' => $form->id,
        'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
        'status' => FeedbackInvitationStatus::Sent,
        'expires_at' => CarbonImmutable::now()->subMinute(),
    ]);

    FeedbackInvitation::query()->whereKey($invitation->id)->update(['status' => $status]);

    app(ExpireFeedbackInvitationAction::class)->execute($invitation->id);
    app(MarkFeedbackInvitationOpenedAction::class)->execute($invitation);

    expect($invitation->fresh()->status)->toBe($status);
})->with([FeedbackInvitationStatus::Submitted, FeedbackInvitationStatus::Cancelled]);

it('does not open an expired invitation', function (): void {
    $form = app(CreateFeedbackFormAction::class)
        ->execute(new CreateFeedbackFormData(name: 'Expired Open Form'));
    $invitation = FeedbackInvitation::query()->create([
        'feedback_form_id' => $form->id,
        'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
        'status' => FeedbackInvitationStatus::Sent,
        'expires_at' => CarbonImmutable::now()->subMinute(),
    ]);

    $result = app(MarkFeedbackInvitationOpenedAction::class)->execute($invitation);

    expect($result->status)->toBe(FeedbackInvitationStatus::Sent)
        ->and($result->opened_at)->toBeNull();
});

it('rolls back the invitation when URL generation fails', function (): void {
    $form = app(CreateFeedbackFormAction::class)->execute(new CreateFeedbackFormData(name: 'Failed URL Form'));
    app()->instance(InvitationUrlGenerator::class, new class implements InvitationUrlGenerator
    {
        public function generate(string $invitationId, string $rawToken): string
        {
            throw new RuntimeException('URL generation failed');
        }
    });

    expect(fn () => app(SendFeedbackInvitationAction::class)->execute($form->id, email: 'example@example.com'))->toThrow(RuntimeException::class)
        ->and(FeedbackInvitation::query()->where('feedback_form_id', $form->id)->count())->toBe(0);
});

it('opens an invitation only once even when passed a stale model', function (): void {
    config()->set('feedback.owner.enabled', false);
    $form = app(CreateFeedbackFormAction::class)->execute(new CreateFeedbackFormData(name: 'Open Once Form'));
    $invitation = FeedbackInvitation::query()->create([
        'feedback_form_id' => $form->id,
        'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
        'status' => FeedbackInvitationStatus::Sent,
    ]);
    Event::fake([FeedbackInvitationOpened::class]);

    $action = app(MarkFeedbackInvitationOpenedAction::class);
    $first = $action->execute($invitation);
    $second = $action->execute($invitation);

    expect($first->status)->toBe(FeedbackInvitationStatus::Opened)
        ->and($second->status)->toBe(FeedbackInvitationStatus::Opened)
        ->and($first->opened_at)->not->toBeNull()
        ->and($second->opened_at->equalTo($first->opened_at))->toBeTrue();

    Event::assertDispatchedTimes(FeedbackInvitationOpened::class, 1);
});

it('rolls back opening an invitation when an opened listener fails', function (): void {
    $form = app(CreateFeedbackFormAction::class)->execute(new CreateFeedbackFormData(name: 'Open Rollback Form'));
    $invitation = FeedbackInvitation::query()->create([
        'feedback_form_id' => $form->id,
        'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
        'status' => FeedbackInvitationStatus::Sent,
    ]);
    Event::listen(FeedbackInvitationOpened::class, static function (): void {
        throw new RuntimeException('Opening failed');
    });

    expect(fn () => app(MarkFeedbackInvitationOpenedAction::class)->execute($invitation))
        ->toThrow(RuntimeException::class, 'Opening failed')
        ->and($invitation->fresh()->status)->toBe(FeedbackInvitationStatus::Sent)
        ->and($invitation->fresh()->opened_at)->toBeNull();
});

it('does not announce invitation opening when persistence is cancelled', function (): void {
    $form = app(CreateFeedbackFormAction::class)->execute(new CreateFeedbackFormData(name: 'Vetoed opening'));
    $invitation = FeedbackInvitation::query()->create([
        'feedback_form_id' => $form->id,
        'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
        'status' => FeedbackInvitationStatus::Sent,
    ]);

    Event::fake([FeedbackInvitationOpened::class]);
    FeedbackInvitation::saving(static fn (): bool => false);

    expect(fn () => app(MarkFeedbackInvitationOpenedAction::class)->execute($invitation))
        ->toThrow(RuntimeException::class, 'Feedback invitation opening was cancelled.');

    expect($invitation->fresh()->status)->toBe(FeedbackInvitationStatus::Sent);
    Event::assertNotDispatched(FeedbackInvitationOpened::class);
});

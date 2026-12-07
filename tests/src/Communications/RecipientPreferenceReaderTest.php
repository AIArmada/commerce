<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Features\RecipientRouting\Actions\SaveRecipientPreference;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceData;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceKey;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use AIArmada\Communications\Features\RecipientRouting\Queries\ReadRecipientPreferences;

it('reads only requested exact keys in the current owner partition with one query', function (): void {
    config()->set('communications.owner.enabled', true);
    config()->set('communications.owner.include_global', true);
    config()->set('communications.owner.auto_assign_on_create', true);

    $recipient = User::factory()->create();
    $other = User::factory()->create();
    $owner = User::factory()->create();
    $foreignOwner = User::factory()->create();
    $base = new RecipientPreferenceKey;
    $family = new RecipientPreferenceKey(scopeType: 'family', scopeKey: 'news');
    $trigger = new RecipientPreferenceKey(scopeType: 'trigger', scopeKey: 'news');
    $writer = app(SaveRecipientPreference::class);
    $reader = app(ReadRecipientPreferences::class);

    OwnerContext::withOwner(null, fn () => $writer->upsert($recipient, $base, new RecipientPreferenceData(timezone: 'UTC')));
    OwnerContext::withOwner($foreignOwner, fn () => $writer->upsert($recipient, $family, new RecipientPreferenceData(enabledAt: now())));
    OwnerContext::withOwner($owner, function () use ($writer, $reader, $recipient, $other, $base, $family, $trigger): void {
        $writer->upsert($recipient, $trigger, new RecipientPreferenceData(enabledAt: now()));
        $writer->upsert($other, $family, new RecipientPreferenceData(enabledAt: now()));
        $connection = (new CommunicationPreference)->getConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $missing = $reader->handle($recipient->getMorphClass(), (string) $recipient->getKey(), $base, $family, $trigger);
            expect($missing[0])->toBeNull()
                ->and($missing[1])->toBeNull()
                ->and($missing[2]?->enabledAt)->not->toBeNull()
                ->and($connection->getQueryLog())->toHaveCount(1);
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $writer->upsert($recipient, $base, new RecipientPreferenceData(timezone: 'Asia/Kuala_Lumpur', metadata: ['channels' => ['mail']]));
        $writer->upsert($recipient, $family, new RecipientPreferenceData(enabledAt: null));

        [$setting, $rule] = $reader->handle($recipient->getMorphClass(), (string) $recipient->getKey(), $base, $family);
        expect($setting?->timezone)->toBe('Asia/Kuala_Lumpur')
            ->and($setting?->metadata)->toBe(['channels' => ['mail']])
            ->and($rule)->not->toBeNull()
            ->and($rule?->enabledAt)->toBeNull();
    });
});

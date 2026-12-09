<?php

declare(strict_types=1);

use AIArmada\Communications\Features\Aggregate\Models\CommunicationAttachment;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationBatch;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationContent;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationRecipient;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationReference;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationThread;
use AIArmada\Communications\Features\Delivery\Models\CommunicationAttempt;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Delivery\Models\CommunicationEvent;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use AIArmada\Communications\Features\Suppressions\Models\CommunicationSuppression;
use AIArmada\Communications\Features\Templates\Models\CommunicationTemplate;
use AIArmada\Communications\Features\Templates\Models\CommunicationTemplateVersion;
use AIArmada\Communications\Features\Tracking\Models\CommunicationTrackingToken;
use AIArmada\Communications\Models\Communication;

test('communication migrations and models use the same canonical logical table names', function (): void {
    $migrationPath = __DIR__ . '/../../../packages/communications/database/migrations';
    $contents = collect(glob($migrationPath . '/*.php'))
        ->map(fn (string $file): string => file_get_contents($file))
        ->implode("\n");

    $tables = [
        CommunicationBatch::class => 'communication_batches',
        CommunicationThread::class => 'communication_threads',
        Communication::class => 'communications',
        CommunicationRecipient::class => 'communication_recipients',
        CommunicationContent::class => 'communication_contents',
        CommunicationDelivery::class => 'communication_deliveries',
        CommunicationAttempt::class => 'communication_attempts',
        CommunicationEvent::class => 'communication_events',
        CommunicationTemplate::class => 'communication_templates',
        CommunicationTemplateVersion::class => 'communication_template_versions',
        CommunicationPreference::class => 'communication_preferences',
        CommunicationSuppression::class => 'communication_suppressions',
        CommunicationAttachment::class => 'communication_attachments',
        CommunicationReference::class => 'communication_references',
        CommunicationTrackingToken::class => 'communication_tracking_tokens',
        CommunicationDestination::class => 'communication_destinations',
        NotificationInbox::class => 'notification_inboxes',
    ];

    foreach ($tables as $model => $table) {
        expect((new $model)->getTable())->toBe($table)
            ->and($contents)->toContain("'{$table}'");
    }

    expect($contents)->not->toContain('communications.database.tables');
});

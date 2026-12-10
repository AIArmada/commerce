<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Models;

use Spatie\WebhookClient\Models\WebhookCall;

final class WebhookRecord extends WebhookCall
{
    protected $table = 'webhook_calls';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'payload' => 'array',
            'attachments' => 'array',
            'exception' => 'array',
            'events' => 'array',
            'verified' => 'boolean',
            'processed' => 'boolean',
            'retry_count' => 'integer',
            'processing_time_ms' => 'float',
            'last_retry_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}

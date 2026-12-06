<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Models;

use Illuminate\Database\Eloquent\Model;

final class WebhookRecord extends Model
{
    protected $table = 'webhook_calls';
}

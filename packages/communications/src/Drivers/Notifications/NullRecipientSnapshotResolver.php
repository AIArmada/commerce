<?php

declare(strict_types=1);

namespace AIArmada\Communications\Drivers\Notifications;

use AIArmada\Communications\Contracts\RecipientSnapshotResolver;
use AIArmada\Communications\Data\RecipientSnapshotData;
use InvalidArgumentException;

class NullRecipientSnapshotResolver implements RecipientSnapshotResolver
{
    public function resolve(mixed $notifiable): RecipientSnapshotData
    {
        if (! is_object($notifiable)) {
            throw new InvalidArgumentException('Notification recipient must be an object.');
        }

        $id = method_exists($notifiable, 'getKey') ? (string) $notifiable->getKey() : (string) spl_object_id($notifiable);

        return new RecipientSnapshotData(identifier: $id);
    }
}

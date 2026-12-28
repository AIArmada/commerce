<?php

declare(strict_types=1);

namespace AIArmada\Communications\Support;

use Illuminate\Notifications\Notification;
use TypeError;

final class NotifiableRouteResolver
{
    public static function resolve(object $notifiable, string $channel): ?string
    {
        $destination = null;

        if (method_exists($notifiable, 'routeNotificationFor')) {
            try {
                $destination = $notifiable->routeNotificationFor($channel);
            } catch (TypeError) {
                $destination = $notifiable->routeNotificationFor($channel, self::blankProbeNotification());
            }
        }

        if ($destination === null || $destination === '') {
            $driverMethod = 'routeNotificationFor' . ucfirst($channel);

            if (method_exists($notifiable, $driverMethod)) {
                try {
                    $destination = $notifiable->{$driverMethod}();
                } catch (TypeError) {
                    $destination = $notifiable->{$driverMethod}(self::blankProbeNotification());
                }
            }
        }

        if (is_array($destination)) {
            $firstKey = array_key_first($destination);

            if (is_string($firstKey) && mb_trim($firstKey) !== '') {
                $destination = $firstKey;
            } else {
                $firstValue = reset($destination);
                $destination = is_string($firstValue) && mb_trim($firstValue) !== '' ? $firstValue : null;
            }
        }

        if (! is_string($destination) || $destination === '') {
            return null;
        }

        return $destination;
    }

    private static function blankProbeNotification(): Notification
    {
        return new class extends Notification {};
    }
}

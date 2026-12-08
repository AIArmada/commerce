<?php

declare(strict_types=1);

namespace AIArmada\Filament\Communications\Support;

final class CommunicationFilterOptions
{
    /**
     * @return array<string, string>
     */
    public static function channels(): array
    {
        return [
            'email' => 'Email',
            'mail' => 'Mail (Laravel)',
            'sms' => 'SMS',
            'push' => 'Push',
            'in_app' => 'In-App',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function providers(): array
    {
        return [
            'ses' => 'SES',
            'sendgrid' => 'SendGrid',
            'twilio' => 'Twilio',
            'slack' => 'Slack',
            'fcm' => 'FCM',
            'apns' => 'APNS',
        ];
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Chip\Support;

final class SensitiveLogData
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function mask(array $data): array
    {
        if (! config('chip.logging.mask_sensitive_data', true)) {
            return $data;
        }

        /** @var array<int, string> $configured */
        $configured = config('chip.logging.sensitive_fields', []);

        $fields = array_map('mb_strtolower', array_merge([
            'api_key', 'api_secret', 'brand_id', 'secret', 'password', 'token', 'authorization',
            'recurring_token', 'recurring_token_id', 'token_id', 'access_token', 'refresh_token',
            'card_number', 'cvv', 'cvc', 'expiry', 'card_mask',
            'email', 'phone', 'mobile', 'full_name', 'first_name', 'last_name',
            'street_address', 'address', 'postal_code', 'zip_code',
            'account_number', 'bank_account', 'iban', 'routing_number',
            'ic_number', 'nric', 'passport', 'tax_id', 'registration_number',
            'personal_code', 'ip_address',
        ], $configured));

        return self::maskRecursive($data, $fields, 0);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<int, string>  $fields
     * @return array<array-key, mixed>
     */
    private static function maskRecursive(array $data, array $fields, int $depth): array
    {
        if ($depth > 10) {
            return ['truncated' => '***MASKED***'];
        }

        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(mb_strtolower($key), $fields, true)) {
                $data[$key] = '***MASKED***';
            } elseif (is_array($value)) {
                $data[$key] = self::maskRecursive($value, $fields, $depth + 1);
            }
        }

        return $data;
    }
}

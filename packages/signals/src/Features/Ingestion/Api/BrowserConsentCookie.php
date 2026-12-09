<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use Illuminate\Http\Request;

final readonly class BrowserConsentCookie
{
    public const string NAME = 'signals_consent';

    public function __construct(
        public string $propertyId,
        public string $subject,
        public string $token,
    ) {}

    public static function read(Request $request): ?self
    {
        $value = $request->cookies->get(self::NAME);

        if (! is_string($value) || mb_strlen($value, '8bit') > 512) {
            return null;
        }

        $parts = explode(':', $value);

        if (count($parts) !== 3 || preg_match('/\A[0-9a-f-]{36}\z/', $parts[0]) !== 1
            || preg_match('/\A[a-f0-9]{64}\z/', $parts[1]) !== 1 || preg_match('/\A[a-f0-9]{64}\z/', $parts[2]) !== 1) {
            return null;
        }

        return new self($parts[0], $parts[1], $parts[2]);
    }

    public function value(): string
    {
        return $this->propertyId . ':' . $this->subject . ':' . $this->token;
    }
}

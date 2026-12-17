<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Support\Catalog;

use InvalidArgumentException;
use JsonException;

final class CatalogCursor
{
    /** @param array<string, mixed> $payload */
    public static function encode(array $payload): string
    {
        $encoded = mb_rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');

        if ($encoded === '') {
            throw new InvalidArgumentException('Catalog cursor is empty.');
        }

        return $encoded;
    }

    /** @return array<string, mixed> */
    public static function decode(string $cursor): array
    {
        if ($cursor === '' || preg_match('/^[A-Za-z0-9\-_]+$/D', $cursor) !== 1) {
            throw new InvalidArgumentException('Catalog cursor is invalid.');
        }

        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);

        if ($decoded === false) {
            throw new InvalidArgumentException('Catalog cursor is invalid.');
        }

        try {
            $payload = json_decode($decoded, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Catalog cursor is invalid.');
        }

        if (! is_array($payload) || array_is_list($payload)) {
            throw new InvalidArgumentException('Catalog cursor is invalid.');
        }

        return $payload;
    }
}

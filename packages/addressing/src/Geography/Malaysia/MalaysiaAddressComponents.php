<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Malaysia;

final class MalaysiaAddressComponents
{
    public const array TOWN_LIKE_SUBDIVISION_TYPES = ['city', 'municipality', 'bandar', 'pekan'];

    /**
     * @return array{locality: ?string, postcode_partner: ?string}
     */
    public static function for(
        ?string $subdivisionName,
        ?string $subdivisionType,
        ?string $districtName,
        ?string $localityName,
        ?string $cityText = null,
    ): array {
        $subdivisionName = self::clean($subdivisionName);
        $districtName = self::clean($districtName);
        $localityName = self::clean($localityName);
        $cityText = self::clean($cityText);

        $townLike = $subdivisionName !== null
            && in_array(mb_strtolower(mb_trim((string) $subdivisionType)), self::TOWN_LIKE_SUBDIVISION_TYPES, true);

        if ($townLike) {
            return ['locality' => null, 'postcode_partner' => $subdivisionName];
        }

        return ['locality' => $localityName ?? $subdivisionName, 'postcode_partner' => $districtName ?? $cityText];
    }

    private static function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = mb_trim($value);

        return $value === '' ? null : $value;
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Data;

final readonly class TrackingLinkSubjectData
{
    /** @param array<string, mixed>|null $metadata */
    public function __construct(
        public string $destinationUrl,
        public ?string $origin,
        public ?string $type,
        public ?string $key,
        public ?string $id,
        public ?string $instance,
        public string $title,
        public ?array $metadata,
    ) {}

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>|null
     */
    public static function sanitizeMetadata(array $metadata): ?array
    {
        $metadata = array_diff_key($metadata, array_flip([
            'affiliate_id', 'affiliate_code', 'affiliate_attribution_id',
            'subject_type', 'subject_key', 'subject_id', 'subject_instance',
            'subject_title_snapshot', 'origin', 'voucher_code', 'program_id',
        ]));

        return $metadata === [] ? null : $metadata;
    }
}

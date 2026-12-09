<?php

declare(strict_types=1);

namespace AIArmada\Commerce\StaticAnalysis;

use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;
use RuntimeException;

final readonly class CommercePolicyCacheMeta implements ResultCacheMetaExtension
{
    public function __construct(private string $projectRoot) {}

    public function getKey(): string
    {
        return 'commerce.policy';
    }

    public function getHash(): string
    {
        $files = [];

        foreach ([
            'tools/commerce-policy/*.php',
            'packages/jnt/src/Features/*/feature.json',
            'packages/jnt/src/Platform/FeatureCatalog.php',
            'packages/shipping/src/Features/*/feature.json',
            'packages/shipping/src/Platform/FeatureCatalog.php',
        ] as $pattern) {
            $matches = glob($this->projectRoot . '/' . $pattern);

            if ($matches === false || $matches === []) {
                throw new RuntimeException("Missing Commerce policy input: {$pattern}");
            }

            foreach ($matches as $file) {
                $hash = hash_file('sha256', $file);

                if ($hash === false) {
                    throw new RuntimeException("Unable to hash Commerce policy input: {$file}");
                }

                $files[mb_substr($file, mb_strlen($this->projectRoot) + 1)] = $hash;
            }
        }

        ksort($files, SORT_STRING);

        return hash('sha256', serialize($files));
    }
}

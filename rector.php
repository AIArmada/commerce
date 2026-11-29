<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/packages',
        __DIR__ . '/tests',
    ])
    ->withSkip([
        __DIR__ . '/packages/*/vendor',
    ])
    ->withParallel()
    ->withCache(cacheDirectory: __DIR__ . '/var/cache/rector')
    ->withTypeCoverageLevel(0)
    ->withDeadCodeLevel(0)
    ->withCodeQualityLevel(0);

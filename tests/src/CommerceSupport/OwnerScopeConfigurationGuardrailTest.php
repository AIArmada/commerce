<?php

declare(strict_types=1);

it('keeps owner scope configuration centralized across package source and config', function (): void {
    $violations = [];
    $root = dirname(__DIR__, 3);

    foreach (glob($root . '/packages/*/{src,config}', GLOB_BRACE | GLOB_ONLYDIR) ?: [] as $directory) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getPathname();
            $contents = file_get_contents($path);

            if ($contents === false) {
                $violations[] = $path . ': unreadable';

                continue;
            }

            if (str_contains($contents, '.features.owner')) {
                $violations[] = $path . ': obsolete owner config key';
            }

            if (str_ends_with($directory, '/config')) {
                continue;
            }

            if (preg_match('/\\$ownerScope\\w*ByDefault\\b/', $contents) === 1) {
                $violations[] = $path . ': legacy model default';
            }

            if (in_array($file->getFilename(), ['OwnerScopeConfigFactory.php', 'SupportServiceProvider.php'], true)) {
                continue;
            }

            if (preg_match('/\\b(?:config\\s*\\(|config\\s*\\(\\s*\\)\\s*->\\s*get\\s*\\(|Config::get\\s*\\()\\s*[\'"][^\'"]+\\.owner\\.(?:enabled|include_global|auto_assign_on_create|owner_type_column|owner_id_column)[\'"]/', $contents) === 1) {
                $violations[] = $path . ': direct scope config read';
            }
        }
    }

    expect($violations)->toBe([]);
});

<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals\Fixtures;

use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotStorage;

final class InMemoryPageSnapshotStorage implements PageSnapshotStorage
{
    /** @var array<string, string> */
    public array $files = [];

    public function put(string $disk, string $path, string $contents): bool
    {
        $this->files[$disk . ':' . $path] = $contents;

        return true;
    }

    public function get(string $disk, string $path): ?string
    {
        return $this->files[$disk . ':' . $path] ?? null;
    }

    public function exists(string $disk, string $path): bool
    {
        return array_key_exists($disk . ':' . $path, $this->files);
    }

    public function delete(string $disk, string $path): bool
    {
        unset($this->files[$disk . ':' . $path]);

        return true;
    }

    /** @return list<string> */
    public function files(string $disk, string $directory): array
    {
        $prefix = $disk . ':' . mb_rtrim($directory, '/') . '/';
        $paths = [];

        foreach (array_keys($this->files) as $key) {
            if (str_starts_with($key, $prefix)) {
                $paths[] = mb_substr($key, mb_strlen($disk . ':'));
            }
        }

        sort($paths, SORT_STRING);

        return $paths;
    }

    public function deleteDirectory(string $disk, string $directory): bool
    {
        $prefix = $disk . ':' . mb_rtrim($directory, '/') . '/';

        foreach (array_keys($this->files) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->files[$key]);
            }
        }

        return true;
    }

    /** @return list<string> */
    public function allPaths(string $disk): array
    {
        $paths = [];

        foreach (array_keys($this->files) as $key) {
            if (str_starts_with($key, $disk . ':')) {
                $paths[] = mb_substr($key, mb_strlen($disk . ':'));
            }
        }

        return $paths;
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Drivers\Exports;

use AIArmada\Affiliates\Contracts\PayoutCsvWriter;
use RuntimeException;
use SplFileObject;

final readonly class LocalPayoutCsvWriter implements PayoutCsvWriter
{
    public function write(string $path, array $rows): void
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create payout export directory.');
        }

        $temporary = @tempnam($directory, '.payout-');

        if ($temporary === false) {
            throw new RuntimeException('Unable to create payout export file.');
        }

        try {
            if (realpath(dirname($temporary)) !== realpath($directory)) {
                throw new RuntimeException('Unable to create payout export file in destination directory.');
            }

            $file = new SplFileObject($temporary, 'w');
            $header = ['affiliate_code', 'reference', 'commission_minor', 'currency', 'status'];
            if ($file->fputcsv($header, escape: '') === false) {
                throw new RuntimeException('Unable to write payout export header.');
            }

            foreach ($rows as $row) {
                $sanitized = array_map(static function (mixed $value): string {
                    $cell = (string) $value;

                    if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                        return "'" . $cell;
                    }

                    return $cell;
                }, $row);

                if ($file->fputcsv($sanitized, escape: '') === false) {
                    throw new RuntimeException('Unable to write payout export row.');
                }
            }

            if (! $file->fflush()) {
                throw new RuntimeException('Unable to flush payout export file.');
            }

            unset($file);

            if (! @rename($temporary, $path)) {
                throw new RuntimeException('Unable to publish payout export file.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Health;

use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;
use Throwable;

abstract class CommerceHealthCheck extends Check
{
    public ?string $name = 'Commerce Health Check';

    abstract protected function performCheck(): Result;

    final public function run(): Result
    {
        try {
            return $this->performCheck();
        } catch (Throwable $e) {
            return Result::make()
                ->failed("Health check failed: {$e->getMessage()}");
        }
    }

    /**
     * Create a successful result with optional meta data.
     *
     * @param  array<string, mixed>  $meta
     */
    protected function success(string $message = 'OK', array $meta = []): Result
    {
        return Result::make()->ok($message)->meta($meta);
    }

    /**
     * Create a failed result with optional meta data.
     *
     * @param  array<string, mixed>  $meta
     */
    protected function failure(string $message, array $meta = []): Result
    {
        return Result::make()->failed($message)->meta($meta);
    }

    /**
     * Create a warning result.
     *
     * @param  array<string, mixed>  $meta
     */
    protected function warning(string $message, array $meta = []): Result
    {
        return Result::make()->warning($message)->meta($meta);
    }
}

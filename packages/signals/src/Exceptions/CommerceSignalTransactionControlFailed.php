<?php

declare(strict_types=1);

namespace AIArmada\Signals\Exceptions;

use RuntimeException;
use Throwable;

final class CommerceSignalTransactionControlFailed extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $context
     */
    private function __construct(string $message, private readonly array $context, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function fromControlFailure(Throwable $controlFailure, ?Throwable $callbackFailure = null): self
    {
        return new self(
            sprintf(
                'Signal recording transaction control failed (%s; see previous exception for details).',
                $controlFailure::class,
            ),
            array_filter([
                'control_failure_class' => $controlFailure::class,
                'callback_failure_class' => $callbackFailure === null ? null : $callbackFailure::class,
            ], static fn (mixed $value): bool => $value !== null),
            $controlFailure,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context;
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Signals\Exceptions\CommerceSignalRecordingFailed;
use AIArmada\Signals\Exceptions\CommerceSignalTransactionControlFailed;
use AIArmada\Signals\Support\TransactionFailureClassifier;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

final readonly class AttemptCommerceSignalRecording
{
    public function __construct(private CommerceSignalsRecorder $recorder) {}

    /**
     * @param  array{method: string, arguments: list<array{property: string|null, type: string}>}  $mapping
     */
    public function inTransaction(object $event, array $mapping): void
    {
        DB::transaction(function () use ($event, $mapping): void {
            $this->attempt($event, $mapping);
        }, 1);
    }

    /**
     * @param  array{method: string, arguments: list<array{property: string|null, type: string}>}  $mapping
     */
    public function attempt(object $event, array $mapping): void
    {
        $phase = 'mapping';
        $resolved = [];

        try {
            $resolved = $this->resolveArguments($event, $mapping);

            if ($resolved === null) {
                return;
            }

            $phase = 'recording';

            $this->recorder->{$mapping['method']}(...$resolved);
        } catch (Throwable $e) {
            if ($e instanceof CommerceSignalTransactionControlFailed
                || $e instanceof DeadlockException
                || TransactionFailureClassifier::causedByConcurrencyError($e)
                || TransactionFailureClassifier::causedByLostConnection($e)) {
                throw $e;
            }

            throw CommerceSignalRecordingFailed::forAutomaticRecording(
                $event::class,
                $mapping['method'],
                $phase,
                $this->diagnosticContext($resolved),
                $e,
            );
        }
    }

    /**
     * @param  array{method: string, arguments: list<array{property: string|null, type: string}>}  $mapping
     * @return list<mixed>|null Null when the event shape is not recordable and must stay a silent no-op.
     */
    private function resolveArguments(object $event, array $mapping): ?array
    {
        $arguments = [];

        foreach ($mapping['arguments'] as $argument) {
            $value = $argument['type'] === 'event'
                ? $event
                : (property_exists($event, (string) $argument['property']) ? $event->{$argument['property']} : null);

            $value = match ($argument['type']) {
                'event' => $value,
                'object' => is_object($value) ? $value : null,
                'model' => $value instanceof Model ? $value : null,
                'scalar' => $value === null || is_scalar($value) ? ($value === null ? null : (string) $value) : null,
                'required_scalar' => is_scalar($value) ? (string) $value : null,
                'numeric_int' => is_numeric($value) ? (int) $value : 0,
                'required_numeric_int' => is_numeric($value) ? (int) $value : null,
                default => null,
            };

            if (in_array($argument['type'], ['required_scalar', 'required_numeric_int'], true)) {
                if ($value === null || $value === '') {
                    throw new InvalidArgumentException(sprintf(
                        'Event [%s] is missing required property [%s].',
                        $event::class,
                        (string) $argument['property'],
                    ));
                }

                $arguments[] = $value;

                continue;
            }

            if ($argument['type'] !== 'event' && $argument['type'] !== 'scalar' && $value === null) {
                return null;
            }

            $arguments[] = $value;
        }

        return $arguments;
    }

    /**
     * @param  list<mixed>  $resolved
     * @return array<string, mixed>
     */
    private function diagnosticContext(array $resolved): array
    {
        try {
            foreach ($resolved as $value) {
                if (! $value instanceof Model) {
                    continue;
                }

                $attributes = $value->getAttributes();

                return array_filter([
                    'source_model_class' => $value::class,
                    'source_id' => $this->contextScalar($value->getKey()),
                    'owner_type' => $this->rawAttribute($attributes, 'owner_type'),
                    'owner_id' => $this->rawAttribute($attributes, 'owner_id'),
                ], static fn (mixed $value): bool => $value !== null);
            }
        } catch (Throwable) {
        }

        return [];
    }

    private function contextScalar(mixed $value): ?string
    {
        if (! is_scalar($value) || is_bool($value)) {
            return null;
        }

        return (string) $value;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function rawAttribute(array $attributes, string $key): ?string
    {
        if (! array_key_exists($key, $attributes)) {
            return null;
        }

        return $this->contextScalar($attributes[$key]);
    }
}

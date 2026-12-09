<?php

declare(strict_types=1);

namespace AIArmada\Cart\Events\Concerns;

use DateTimeImmutable;
use Illuminate\Support\Str;

trait HasCartEventData
{
    private string $eventId;

    private DateTimeImmutable $occurredAt;

    public function getEventId(): string
    {
        return $this->eventId ?? (string) Str::uuid();
    }

    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt ?? new DateTimeImmutable;
    }

    /**
     * Get event metadata for logging and tracing.
     *
     * @return array<string, mixed>
     */
    public function getEventMetadata(): array
    {
        $request = request();

        return [
            'event_id' => $this->getEventId(),
            'occurred_at' => $this->getOccurredAt()->format('c'),
            'user_agent' => $request->userAgent(),
            'ip_address' => $request->ip(),
            'correlation_id' => $request->header('X-Correlation-ID'),
        ];
    }

    /**
     * Get the event payload as an array.
     *
     * Override this in your event class to provide specific payload data.
     *
     * @return array<string, mixed>
     */
    public function toEventPayload(): array
    {
        return $this->toArray();
    }

    /** @return array<string, mixed> */
    abstract public function toArray(): array;

    protected function initializeEventData(): void
    {
        $this->eventId = (string) Str::uuid();
        $this->occurredAt = new DateTimeImmutable;
    }
}

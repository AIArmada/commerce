<?php

declare(strict_types=1);

namespace AIArmada\Communications\Data;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class QuietHoursWindow
{
    private int $start;

    private int $end;

    public function __construct(string $start, string $end, private DateTimeZone $timezone)
    {
        $this->start = self::seconds($start);
        $this->end = self::seconds($end);
    }

    public function contains(DateTimeImmutable $instant): bool
    {
        $current = self::seconds($instant->setTimezone($this->timezone)->format('H:i:s'));

        return $this->start <= $this->end
            ? $current >= $this->start && $current <= $this->end
            : $current >= $this->start || $current <= $this->end;
    }

    public function nextAllowedAt(DateTimeImmutable $instant): ?DateTimeImmutable
    {
        if (! $this->contains($instant) || ($this->end + 1) % 86400 === $this->start) {
            return null;
        }

        $cursor = $instant->setTimezone($this->timezone);
        $timestamp = $cursor->getTimestamp();
        $transitions = $this->timezone->getTransitions($timestamp, $timestamp + 3 * 86400) ?: [];

        foreach ($transitions as $transition) {
            if ($transition['ts'] <= $cursor->getTimestamp()) {
                continue;
            }

            $candidate = $this->nextEnd($cursor);

            if ($candidate->getTimestamp() < $transition['ts']) {
                return $candidate;
            }

            $cursor = $cursor->setTimestamp($transition['ts']);

            if (! $this->contains($cursor)) {
                return $cursor;
            }
        }

        return $this->nextEnd($cursor);
    }

    private function nextEnd(DateTimeImmutable $cursor): DateTimeImmutable
    {
        $current = self::seconds($cursor->format('H:i:s'));
        $delta = $this->end + 1 - $current;

        if ($delta <= 0) {
            $delta += 86400;
        }

        return $cursor->setTimestamp($cursor->getTimestamp() + $delta);
    }

    private static function seconds(string $time): int
    {
        if (preg_match('/\A([01][0-9]|2[0-3]):([0-5][0-9]):([0-5][0-9])\z/', $time, $parts) !== 1) {
            throw new InvalidArgumentException('Quiet hours must use HH:MM:SS.');
        }

        return (int) $parts[1] * 3600 + (int) $parts[2] * 60 + (int) $parts[3];
    }
}

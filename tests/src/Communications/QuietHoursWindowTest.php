<?php

declare(strict_types=1);

use AIArmada\Communications\Data\QuietHoursWindow;

it('resolves quiet hours against real instants and inclusive boundaries', function (string $start, string $end, string $timezone, string $now, bool $quiet, ?string $expected): void {
    $window = new QuietHoursWindow($start, $end, new DateTimeZone($timezone));
    $instant = new DateTimeImmutable($now);

    expect($window->contains($instant))->toBe($quiet)
        ->and($window->nextAllowedAt($instant)?->format(DATE_ATOM))->toBe($expected);

    if ($expected !== null) {
        expect($window->contains(new DateTimeImmutable($expected)))->toBeFalse();
    }
})->with([
    ['22:00:00', '07:00:00', 'Asia/Kuala_Lumpur', '2026-12-07T23:00:00+08:00', true, '2026-12-08T07:00:01+08:00'],
    ['22:00:00', '07:00:00', 'Asia/Kuala_Lumpur', '2026-12-07T07:00:00+08:00', true, '2026-12-07T07:00:01+08:00'],
    ['22:00:00', '07:00:00', 'Asia/Kuala_Lumpur', '2026-12-07T07:00:01+08:00', false, null],
    ['01:00:00', '02:30:00', 'America/New_York', '2026-03-08T01:59:59-05:00', true, '2026-03-08T03:00:00-04:00'],
    ['01:00:00', '01:30:00', 'America/New_York', '2026-11-01T01:15:00-04:00', true, '2026-11-01T01:30:01-04:00'],
    ['01:00:00', '01:30:00', 'America/New_York', '2026-11-01T01:15:00-05:00', true, '2026-11-01T01:30:01-05:00'],
    ['01:30:00', '02:30:00', 'America/New_York', '2026-11-01T01:59:59-04:00', true, '2026-11-01T01:00:00-05:00'],
    ['00:00:00', '23:59:59', 'UTC', '2026-12-07T12:00:00+00:00', true, null],
    ['00:00:00', '00:00:00', 'UTC', '2026-12-07T00:00:00+00:00', true, '2026-12-07T00:00:01+00:00'],
    ['09:00:00', '17:00:00', 'UTC', '2026-12-07T09:00:00+00:00', true, '2026-12-07T17:00:01+00:00'],
    ['09:00:00', '17:00:00', 'UTC', '2026-12-07T08:59:59+00:00', false, null],
]);

it('rejects invalid quiet hours', function (): void {
    expect(fn () => new QuietHoursWindow('24:00:00', '07:00:00', new DateTimeZone('UTC')))
        ->toThrow(InvalidArgumentException::class);
});

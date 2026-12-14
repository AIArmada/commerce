<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers;

use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class ExternalProgramAttributionAuthority implements ProgramAttributionAuthority
{
    public function decide(?CarbonImmutable $engineTouch, CarbonImmutable $networkTouch, ?string $reportedWinner, ?string $reportedReason, bool $managed): array
    {
        if ($managed) {
            throw AffiliatesNotInstalled::forFeature('managed program attribution');
        }

        if (! in_array($reportedWinner, ['engine', 'network'], true) || $reportedReason === null || mb_trim($reportedReason) === '') {
            throw new InvalidArgumentException('An external program must provide its verified attribution decision.');
        }

        return [
            'attribution_winner' => $reportedWinner,
            'attribution_decision_reason' => $reportedReason,
        ];
    }
}

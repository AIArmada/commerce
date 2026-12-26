<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Contracts;

interface AdminPanelContribution
{
    public const int PROPERTY = 0;

    public const int GOAL = 1;

    public const int SEGMENT = 2;

    public const int SAVED_REPORT = 3;

    public const int ALERT_RULE = 4;

    public const int ALERT_LOG = 5;

    public const int INTERACTION_RULE = 6;

    /** @return array<int, class-string> */
    public function pages(): array;

    /** @return array<int, class-string> */
    public function resources(): array;
}

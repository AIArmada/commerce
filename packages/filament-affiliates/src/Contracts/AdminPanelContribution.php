<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Contracts;

use Filament\Widgets\Widget;

interface AdminPanelContribution
{
    public function priority(): int;

    /** @param array<string, bool> $features
     * @return list<class-string>
     */
    public function resources(array $features): array;

    /** @param array<string, bool> $features
     * @return list<class-string>
     */
    public function pages(array $features): array;

    /** @param array<string, bool> $features
     * @return list<class-string<Widget>>
     */
    public function widgets(array $features): array;
}

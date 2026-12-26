<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Contracts;

interface WorkspaceNavigation
{
    /**
     * @param  array<int, class-string>  $pages
     * @param  array<int, class-string>  $resources
     * @return array{groups:array<string,list<array<string,mixed>>>,activeGroup:?string,shortcuts:array<string,string>}
     */
    public function items(array $pages, array $resources): array;
}

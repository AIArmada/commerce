<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Templates\Api;

interface TemplatesApi
{
    /** @return class-string */
    public function templateModelClass(): string;

    /** @return class-string */
    public function versionModelClass(): string;
}

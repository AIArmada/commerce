<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface IngestionApi
{
    /** @return class-string */
    public function trackedPropertyModelClass(): string;

    /** @return class-string */
    public function signalIdentityModelClass(): string;

    /** @return class-string */
    public function signalSessionModelClass(): string;

    /** @return class-string */
    public function signalEventModelClass(): string;
}

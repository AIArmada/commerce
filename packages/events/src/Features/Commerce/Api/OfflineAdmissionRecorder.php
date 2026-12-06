<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Api;

interface OfflineAdmissionRecorder
{
    public function record(OfflineAdmissionRecordedData $record): void;
}

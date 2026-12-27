<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Exceptions;

use InvalidArgumentException;

final class ExportConcurrencyCapExceededException extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('The maximum number of unexpired exports has been reached.');
    }
}

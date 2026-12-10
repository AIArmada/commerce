<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @mixin Model
 *
 * @phpstan-require-extends Model
 */
trait FiresLifecycleEvents
{
    public function fireLifecycleEvent(string $event, bool $halt = true): mixed
    {
        return $this->fireModelEvent($event, $halt);
    }
}

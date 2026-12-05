<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Actions;

use AIArmada\Tax\Queries\ExemptableEntityQuery;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;

final readonly class ValidateExemptableEntityAction
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function execute(array $data): array
    {
        $type = $data['exemptable_type'] ?? null;
        $id = $data['exemptable_id'] ?? null;

        if (! is_string($type)) {
            throw new AuthorizationException('Invalid tax exemption entity.');
        }

        $class = ExemptableEntityQuery::resolve($type);

        if ($class === null || ! is_a($class, Model::class, true) || (! is_string($id) && ! is_int($id)) || (string) $id === '') {
            throw new AuthorizationException('Invalid tax exemption entity.');
        }

        $id = (string) $id;
        $query = ExemptableEntityQuery::scope($class::query());

        if ((in_array(HasUuids::class, class_uses_recursive($class), true) && ! Str::isUuid($id)) || ! $query->whereKey($id)->exists()) {
            throw new AuthorizationException('Exemptable entity is not accessible in the current owner scope.');
        }

        $data['exemptable_type'] = Relation::getMorphAlias($class) ?? $class;
        $data['exemptable_id'] = $id;

        return $data;
    }
}

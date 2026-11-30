<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Pricing\Models\PriceList;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final readonly class EnsurePriceListBySlug
{
    /** @param array<string, mixed> $attributes */
    public function execute(string $slug, array $attributes): PriceList
    {
        $name = Arr::get($attributes, 'name');

        if (! is_string($name) || mb_trim($name) === '') {
            throw new InvalidArgumentException('A price list name is required.');
        }

        return DB::transaction(function () use ($slug, $attributes, $name): PriceList {
            $query = PriceList::query();
            $owner = null;

            if (OwnerScopeConfigFactory::fromConfig('pricing.owner')->enabled) {
                $owner = OwnerContext::resolve();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $query->forOwner($owner, false);
            } else {
                $query->globalOnly();
            }

            $list = (clone $query)->where('slug', $slug)->lockForUpdate()->first();

            if ($list === null) {
                try {
                    $list = DB::transaction(function () use ($slug, $attributes, $owner, $name): PriceList {
                        $candidate = new PriceList([
                            ...Arr::except($attributes, ['id', 'slug', 'owner_type', 'owner_id']),
                            'slug' => $slug,
                            'name' => $name,
                        ]);

                        if ($owner !== null) {
                            $candidate->assignOwner($owner);
                        }

                        if (! $candidate->save()) {
                            throw new RuntimeException('Pricing record write was cancelled.');
                        }

                        return $candidate;
                    });

                    return $list;
                } catch (UniqueConstraintViolationException $exception) {
                    $list = (clone $query)->where('slug', $slug)->lockForUpdate()->first();

                    if ($list === null) {
                        throw $exception;
                    }
                }
            }

            $list->fill(Arr::except($attributes, ['id', 'slug', 'owner_type', 'owner_id']));

            if ($list->isDirty() && ! $list->save()) {
                throw new RuntimeException('Pricing record write was cancelled.');
            }

            return $list;
        }, 3);
    }
}

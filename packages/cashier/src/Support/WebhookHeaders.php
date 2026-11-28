<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

use Symfony\Component\HttpFoundation\HeaderBag;

final readonly class WebhookHeaders
{
    /**
     * @param  array<string, array<string, true>>  $values
     */
    private function __construct(private array $values) {}

    /**
     * @param  array<string, mixed>|HeaderBag  $headers
     */
    public static function from(array | HeaderBag $headers): self
    {
        if ($headers instanceof HeaderBag) {
            $headers = $headers->all();
        }

        $values = [];

        foreach ($headers as $name => $value) {
            $name = mb_strtolower(mb_trim((string) $name));

            if ($name === '') {
                continue;
            }

            foreach (is_array($value) ? $value : [$value] as $item) {
                if (! is_scalar($item)) {
                    continue;
                }

                $item = mb_trim((string) $item);

                if ($item === '') {
                    continue;
                }

                $values[$name][$item] = true;
            }
        }

        return new self($values);
    }

    public function single(string ...$names): ?string
    {
        $values = $this->matchingValues($names);

        if (count($values) !== 1) {
            return null;
        }

        return array_key_first($values);
    }

    public function hasAmbiguousValues(string ...$names): bool
    {
        return count($this->matchingValues($names)) > 1;
    }

    /**
     * @param  list<string>  $names
     * @return array<string, true>
     */
    private function matchingValues(array $names): array
    {
        $values = [];

        foreach ($names as $name) {
            foreach (array_keys($this->values[mb_strtolower($name)] ?? []) as $value) {
                $values[(string) $value] = true;
            }
        }

        return $values;
    }
}

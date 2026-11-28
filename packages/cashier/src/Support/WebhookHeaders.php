<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

use Symfony\Component\HttpFoundation\HeaderBag;

final readonly class WebhookHeaders
{
    /**
     * @param  array<string, list<mixed>>  $values
     */
    private function __construct(private array $values) {}

    /**
     * @param  array<string, mixed>|HeaderBag  $headers
     */
    public static function from(array | HeaderBag $headers): self
    {
        $values = [];

        foreach ($headers instanceof HeaderBag ? $headers->all() : $headers as $name => $value) {
            if (is_string($name)) {
                $values[mb_strtolower($name)][] = $value;
            }
        }

        return new self($values);
    }

    public function single(string $name): ?string
    {
        $values = $this->values[mb_strtolower($name)] ?? [];

        if (count($values) !== 1) {
            return null;
        }

        $value = $values[0];

        if (is_array($value)) {
            if (! array_is_list($value) || count($value) !== 1) {
                return null;
            }

            $value = $value[0];
        }

        if (! is_string($value)) {
            return null;
        }

        $value = mb_trim($value);

        return $value === '' ? null : $value;
    }
}

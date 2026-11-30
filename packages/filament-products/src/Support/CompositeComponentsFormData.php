<?php

declare(strict_types=1);

namespace AIArmada\FilamentProducts\Support;

use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\ProductComponent;
use Illuminate\Validation\ValidationException;

final class CompositeComponentsFormData
{
    /**
     * @return list<array{
     *     component_product_id: string,
     *     component_variant_id: string|null,
     *     quantity: int,
     *     position: int,
     *     unit_price: int|null,
     *     metadata_json: string|null
     * }>
     */
    public static function fromProduct(Product $product): array
    {
        return array_values(ProductComponent::query()
            ->where('product_id', $product->getKey())
            ->ordered()
            ->get()
            ->map(static fn (ProductComponent $component): array => [
                'component_product_id' => (string) $component->component_product_id,
                'component_variant_id' => $component->variant_id !== null ? (string) $component->variant_id : null,
                'quantity' => (int) $component->quantity,
                'position' => (int) $component->position,
                'unit_price' => $component->unit_price,
                'metadata_json' => $component->metadata !== null
                    ? json_encode($component->metadata, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)
                    : null,
            ])
            ->all());
    }

    /**
     * @param  array<array-key, mixed>  $components
     * @return list<array{
     *     component_product_id: string,
     *     variant_id: string|null,
     *     quantity: int,
     *     position: int
     * }>
     */
    public static function toActionPayload(array $components): array
    {
        $payload = [];

        foreach ($components as $component) {
            if (! is_array($component)) {
                continue;
            }

            $componentProductId = mb_trim((string) ($component['component_product_id'] ?? ''));

            if ($componentProductId === '') {
                continue;
            }

            $variantId = mb_trim((string) ($component['component_variant_id'] ?? ''));

            $payload[] = [
                'component_product_id' => $componentProductId,
                'variant_id' => $variantId !== '' ? $variantId : null,
                'quantity' => self::integerField($component['quantity'] ?? null, 'quantity', 1),
                'position' => self::integerField($component['position'] ?? count($payload), 'position', 0),
                'unit_price' => $component['unit_price'] ?? null,
                'metadata' => isset($component['metadata_json']) && mb_trim((string) $component['metadata_json']) !== ''
                    ? json_decode((string) $component['metadata_json'], true, 512, JSON_THROW_ON_ERROR)
                    : null,
            ];
        }

        return $payload;
    }

    private static function integerField(mixed $value, string $field, int $minimum): int
    {
        $number = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum, 'max_range' => 2147483647]])
            : false;

        if ($number === false) {
            throw ValidationException::withMessages([
                'data.components' => "Component {$field} must be an integer between {$minimum} and 2147483647.",
            ]);
        }

        return $number;
    }
}

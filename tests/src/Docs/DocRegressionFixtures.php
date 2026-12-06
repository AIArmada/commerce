<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Docs;

use AIArmada\Commerce\Tests\Fixtures\Models\User;

final class DocRegressionFixtures
{
    public static function owner(string $name): User
    {
        return User::query()->create([
            'name' => $name,
            'email' => str()->slug($name) . '-' . uniqid() . '@example.test',
            'password' => bcrypt('password'),
        ]);
    }

    public static function items(): array
    {
        return [['name' => 'Item', 'quantity' => 1, 'unit_price_minor' => 100]];
    }
}

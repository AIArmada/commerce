<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Database\Factories;

use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * @extends Factory<Pass>
 */
final class PassFactory extends Factory
{
    protected $model = Pass::class;

    public function forHost(Model $host): static
    {
        return $this->state(fn (): array => [
            'ticketable_type' => $host->getMorphClass(),
            'ticketable_id' => (string) $host->getKey(),
            'ticket_type_id' => fn (): string => TicketType::factory()->forHost($host)->create()->getKey(),
        ]);
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Pass $pass): void {
            if ($pass->getAttribute('ticketable_type') === 'missing-ticketable-host') {
                throw new RuntimeException('PassFactory requires a ticketable host. Use Pass::factory()->forHost($host).');
            }
        });
    }

    public function definition(): array
    {
        return [
            'ticketable_type' => 'missing-ticketable-host',
            'ticketable_id' => $this->faker->uuid(),
            'ticket_type_id' => fn (): never => throw new RuntimeException('PassFactory requires a ticketable host. Use Pass::factory()->forHost($host).'),
            'pass_no' => 'PASS-' . mb_strtoupper($this->faker->unique()->bothify('??????')),
            'qr_code' => (string) $this->faker->uuid(),
            'barcode' => $this->faker->bothify(str_repeat('?', 16)),
            'status' => 'issued',
            'issued_at' => now(),
            'metadata' => null,
        ];
    }
}

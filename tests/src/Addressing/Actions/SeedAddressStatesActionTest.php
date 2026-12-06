<?php

declare(strict_types=1);

use AIArmada\Addressing\Contracts\StateDatasetSeeder;
use AIArmada\Addressing\Features\Geography\Models\State;

beforeEach(function (): void {
    $this->seedCountry('US');
    $this->action = app(StateDatasetSeeder::class);
});

it('seeds codeless states with null codes and matches them by name on reseed', function (): void {
    $this->action->execute([
        ['name' => 'Codeless', 'country_code' => 'US'],
    ]);

    $state = State::where('name', 'Codeless')->firstOrFail();

    expect($state->code)->toBeNull();

    $second = $this->action->execute([
        ['name' => 'Codeless', 'country_code' => 'US'],
    ]);

    expect(State::where('name', 'Codeless')->count())->toBe(1)
        ->and(State::where('name', 'Codeless')->firstOrFail()->id)->toBe($state->id)
        ->and($second['created'])->toBe(0)
        ->and($second['skipped'])->toBe(1);
});

it('seeds coded states and is idempotent', function (): void {
    $rows = [
        ['name' => 'Alpha', 'state_code' => 'AA', 'country_code' => 'US'],
        ['name' => 'Beta', 'state_code' => 'BB', 'country_code' => 'US'],
    ];

    $first = $this->action->execute($rows);

    expect($first['created'])->toBe(2)
        ->and(State::query()->orderBy('code')->pluck('name', 'code')->all())->toBe(['AA' => 'Alpha', 'BB' => 'Beta']);

    $second = $this->action->execute($rows);

    expect($second['created'])->toBe(0)
        ->and($second['updated'])->toBe(0)
        ->and($second['skipped'])->toBe($first['created']);
});

<?php

declare(strict_types=1);

use AIArmada\Ticketing\Contracts\TicketableInterface;
use AIArmada\Ticketing\Data\PricingMode;
use AIArmada\Ticketing\Enums\TicketTypeVisibility;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\TicketTypes\Actions\EnsureTicketTypeAction;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::create('test_ticketables', function ($table): void {
        $table->uuid('id')->primary();
        $table->timestamps();
    });
    $this->ticketable = new class extends Model implements TicketableInterface
    {
        protected $table = 'test_ticketables';

        public $incrementing = false;

        protected $keyType = 'string';

        public function ticketTypes(): MorphMany
        {
            return $this->morphMany(TicketType::class, 'ticketable');
        }

        public function passes(): MorphMany
        {
            return $this->morphMany(Pass::class, 'ticketable');
        }

        public function effectivePricingMode(): PricingMode
        {
            return PricingMode::Paid;
        }

        public function transferWindowEndsAt(): ?CarbonImmutable
        {
            return null;
        }
    };
    $this->ticketable->id = '11111111-1111-4111-8111-000000000001';
    $this->ticketable->save();
});

it('creates a ticket type', function (): void {
    $ticketType = app(EnsureTicketTypeAction::class)->handle($this->ticketable, [
        'name' => 'General Admission',
        'code' => 'GA',
        'price' => 50000,
        'currency' => 'MYR',
    ]);

    expect($ticketType)->toBeInstanceOf(TicketType::class)
        ->and($ticketType->name)->toBe('General Admission')
        ->and($ticketType->code)->toBe('GA')
        ->and($ticketType->price)->toBe(50000);
});

it('validates ticket type status on creation', function (): void {
    $ticketType = app(EnsureTicketTypeAction::class)->handle($this->ticketable, [
        'name' => 'Default Status',
        'code' => 'DS',
    ]);

    expect($ticketType->status)->toBe('active');
});

it('casts visibility and excludes hidden ticket types from public queries', function (): void {
    $hidden = app(EnsureTicketTypeAction::class)->handle($this->ticketable, [
        'name' => 'Hidden Ticket',
        'code' => 'HID',
        'visibility' => TicketTypeVisibility::Hidden,
    ]);
    $public = app(EnsureTicketTypeAction::class)->handle($this->ticketable, [
        'name' => 'Public Ticket',
        'code' => 'PUB',
        'visibility' => TicketTypeVisibility::Public,
    ]);

    expect($hidden->visibility)->toBe(TicketTypeVisibility::Hidden)
        ->and($hidden->isHidden())->toBeTrue()
        ->and(TicketType::public()->pluck('id'))->toContain($public->id)
        ->and(TicketType::public()->pluck('id'))->not->toContain($hidden->id);
});

<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateDirectory;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Support\Models\AffiliateSupportMessage;
use AIArmada\Affiliates\Features\Support\Models\AffiliateSupportTicket;
use AIArmada\Affiliates\States\Active;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

describe('AffiliateSupportMessage Model', function (): void {
    beforeEach(function (): void {
        $this->affiliate = Affiliate::create([
            'code' => 'SUPPORT-MSG-' . uniqid(),
            'name' => 'Support Message Test',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        $this->ticket = AffiliateSupportTicket::create([
            'affiliate_id' => $this->affiliate->id,
            'subject' => 'Test Ticket',
            'status' => 'open',
            'priority' => 'normal',
        ]);
    });

    it('can be created with required fields', function (): void {
        $message = AffiliateSupportMessage::create([
            'ticket_id' => $this->ticket->id,
            'message' => 'This is a test message.',
            'is_staff_reply' => false,
        ]);

        expect($message)->toBeInstanceOf(AffiliateSupportMessage::class)
            ->and($message->message)->toBe('This is a test message.')
            ->and($message->is_staff_reply)->toBeFalse()
            ->and($message->ticket())->toBeInstanceOf(BelongsTo::class)
            ->and($message->ticket->id)->toBe($this->ticket->id);
    });

    it('resolves affiliate identity without an ORM relationship', function (): void {
        $message = AffiliateSupportMessage::create([
            'ticket_id' => $this->ticket->id,
            'affiliate_id' => $this->affiliate->id,
            'message' => 'Test message from affiliate',
            'is_staff_reply' => false,
        ]);

        $affiliate = app(AffiliateDirectory::class)->findById((string) $message->affiliate_id);

        expect($affiliate?->id)->toBe($this->affiliate->id)
            ->and(method_exists($message, 'affiliate'))->toBeFalse()
            ->and($message->refresh()->staff_id)->toBeNull();
    });

    it('can be created as staff reply', function (): void {
        $message = AffiliateSupportMessage::create([
            'ticket_id' => $this->ticket->id,
            'staff_id' => 'staff_123',
            'message' => 'Staff response',
            'is_staff_reply' => 1,
        ]);

        expect($message->refresh()->is_staff_reply)->toBeTrue()
            ->and($message->staff_id)->toBe('staff_123')
            ->and($message->affiliate_id)->toBeNull();
    });

});

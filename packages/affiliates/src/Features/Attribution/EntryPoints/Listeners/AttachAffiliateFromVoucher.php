<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\EntryPoints\Listeners;

use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateDirectory;
use AIArmada\Vouchers\Events\VoucherApplied;

final class AttachAffiliateFromVoucher
{
    public function __construct(
        private readonly AffiliateDirectory $affiliateLookup,
        private readonly CartAttribution $cartAttribution,
    ) {}

    public function handle(VoucherApplied $event): void
    {
        $voucher = $event->voucher;

        $metadata = $voucher->metadata ?? [];

        $context = [
            'voucher_code' => $voucher->code,
            'source' => 'voucher',
            'utm_campaign' => $metadata['campaign'] ?? null,
            'metadata' => ['voucher_id' => $voucher->id],
        ];

        if ($voucher->affiliateCommissionType && $voucher->affiliateCommissionValue !== null) {
            $context['commission_override'] = [
                'type' => $voucher->affiliateCommissionType,
                'value' => $voucher->affiliateCommissionValue,
            ];
        }

        if ($voucher->affiliateProgramId) {
            $context['affiliate_program_id'] = $voucher->affiliateProgramId;
        }

        if ($voucher->affiliateUplineLevels) {
            $context['upline_levels'] = $voucher->affiliateUplineLevels;
        }

        $cookieValue = $this->resolveCookieValue();

        if ($cookieValue) {
            $context['cookie_value'] = $cookieValue;
        }

        if ($voucher->affiliateId !== null) {
            $affiliate = $this->affiliateLookup->findById($voucher->affiliateId);

            if ($affiliate !== null && $affiliate->canBeAttributed) {
                $this->cartAttribution->attach($affiliate->id, $event->cart, $context);
            }

            return;
        }

        if (! $this->shouldMatchDefaultVoucherCode()) {
            return;
        }

        $affiliate = $this->affiliateLookup->findByDefaultVoucherCode($event->voucher->code);

        if ($affiliate === null || ! $affiliate->canBeAttributed) {
            return;
        }

        $this->cartAttribution->attach($affiliate->id, $event->cart, $context);
    }

    private function shouldMatchDefaultVoucherCode(): bool
    {
        return (bool) config('affiliates.integrations.vouchers.match_default_voucher_code', true);
    }

    private function resolveCookieValue(): ?string
    {
        if (! config('affiliates.cookies.enabled', true)) {
            return null;
        }

        if (! app()->bound('request')) {
            return null;
        }

        $value = request()->cookie(config('affiliates.cookies.name', 'affiliate_session'));

        return is_string($value) ? $value : null;
    }
}

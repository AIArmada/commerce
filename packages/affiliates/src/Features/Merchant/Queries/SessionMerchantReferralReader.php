<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Merchant\Queries;

use AIArmada\Affiliates\Features\Merchant\Actions\ClearMerchantReferral;
use AIArmada\Affiliates\Features\Merchant\Api\MerchantReferralContext;
use AIArmada\Affiliates\Features\Merchant\Api\MerchantReferralReader;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

final readonly class SessionMerchantReferralReader implements MerchantReferralReader
{
    public function __construct(private ClearMerchantReferral $clearReferral) {}

    public function read(Session $session): ?MerchantReferralContext
    {
        $key = (string) config('affiliates.merchant.session_key', 'affiliate_network.link_code');
        $code = $session->get($key);
        $timestamp = $session->get($key . '_clicked_at');

        if (! is_string($code) || $code === '' || ! is_string($timestamp) || $timestamp === '') {
            return null;
        }

        try {
            $clickedAt = CarbonImmutable::createFromFormat('Y-m-d\\TH:i:sP', $timestamp);
        } catch (InvalidFormatException) {
            return null;
        }

        if (! $clickedAt instanceof CarbonImmutable) {
            return null;
        }

        $stored = $session->get($key . '_sub_ids', []);
        $subIds = [];

        if (is_array($stored)) {
            foreach (['sub1', 'sub2', 'sub3'] as $subId) {
                $value = $stored[$subId] ?? null;

                if (is_string($value) && $value !== '' && mb_strlen($value) <= 255) {
                    $subIds[$subId] = $value;
                }
            }
        }

        $clickId = $session->get($key . '_click_id');

        return new MerchantReferralContext($code, $clickedAt, $subIds, is_string($clickId) && Str::isUuid($clickId) ? $clickId : null);
    }

    public function clear(Session $session): void
    {
        $this->clearReferral->execute($session);
    }
}

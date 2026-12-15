<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Support;

use AIArmada\Affiliates\Contracts\PayerPayoutRouter;
use AIArmada\Affiliates\Contracts\PayoutProcessorInterface;
use AIArmada\Affiliates\Contracts\PayoutProcessorRegistry;
use AIArmada\Affiliates\Data\PayoutRequest;
use LogicException;

final class PayoutRouting
{
    public static function route(string $payerReference, string $methodType): string
    {
        if (app()->bound(PayerPayoutRouter::class)) {
            return PayerReference::validate(app(PayerPayoutRouter::class)->routeReference($payerReference, $methodType));
        }

        if (PayerReference::configured() === $payerReference) {
            return 'single-payer';
        }

        throw new LogicException('Payout submission requires an approved payer-specific provider route.');
    }

    public static function processor(PayoutRequest $request, PayoutProcessorRegistry $registry): PayoutProcessorInterface
    {
        $method = $request->providerMethodType;
        $route = $request->providerRouteReference;

        if ($method === null || $route === null || self::route($request->payerReference, $method) !== $route) {
            throw new LogicException('Payout provider route is missing or no longer authorized.');
        }

        if (app()->bound(PayerPayoutRouter::class)) {
            return app(PayerPayoutRouter::class)->processor($request->payerReference, $method, $route);
        }

        return $registry->make($method);
    }
}

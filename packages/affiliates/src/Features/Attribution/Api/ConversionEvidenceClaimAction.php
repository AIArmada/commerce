<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

enum ConversionEvidenceClaimAction: string
{
    case MerchantConfirm = 'merchant_confirm';
    case MerchantDispute = 'merchant_dispute';
    case RequestEvidence = 'request_evidence';
    case ProvideEvidence = 'provide_evidence';
    case Corroborate = 'corroborate';
    case Reject = 'reject';
    case Appeal = 'appeal';
}

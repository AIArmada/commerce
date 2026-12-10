<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Features\Tracking\EntryPoints\Webhooks;

use AIArmada\CommerceSupport\Features\Webhooks\Api\ValidateWebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Spatie\WebhookClient\SignatureValidator\SignatureValidator;
use Spatie\WebhookClient\WebhookConfig;

final class JntSpatieSignatureValidator implements SignatureValidator
{
    public function isValid(Request $request, WebhookConfig $config): bool
    {
        $signature = $request->header('digest');

        if (empty($signature)) {
            return false;
        }

        $secret = $config->signingSecret;

        if (empty($secret)) {
            return false;
        }

        $bizContent = $this->payloadForSigning($request);

        if (mb_strlen($bizContent, '8bit') > max(1, (int) config('jnt.webhooks.max_biz_content_bytes', 1048576))) {
            return false;
        }

        if (! config('jnt.webhooks.verify_signature', true)) {
            if (app()->environment('production')) {
                Log::channel(config('jnt.logging.channel', 'stack'))
                    ->error('J&T webhook signature verification cannot be disabled in production');

                return false;
            }

            return true;
        }

        $runtimeSecret = (string) config('jnt.private_key', '');

        if ($runtimeSecret !== '') {
            $secret = $runtimeSecret;
        }

        if ($bizContent === '' || $bizContent === '0') {
            return false;
        }

        return app(ValidateWebhookSignature::class)->isValid(
            signature: $signature,
            signingSecret: $secret,
            payload: $bizContent,
            timestamp: null,
            enforceTimestamp: false,
            timestampToleranceSeconds: 300,
            hashAlgorithm: 'md5',
            computeSignature: fn (string $payload, string $secret): string => base64_encode(md5($payload . $secret, true)),
        );
    }

    private function payloadForSigning(Request $request): string
    {
        $payload = $request->input('bizContent', '');

        return is_string($payload) ? $payload : '';
    }
}

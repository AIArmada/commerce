<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Payments\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Docs\Contracts\DocumentPaymentEditor;
use AIArmada\Docs\Features\Payments\Models\DocPayment;
use AIArmada\Docs\Models\Doc;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;
use Throwable;

final readonly class EditDocPayment implements DocumentPaymentEditor
{
    public function edit(string $docId, string $paymentId, array $data): void
    {
        (new Doc)->getConnection()->transaction(function () use ($docId, $paymentId, $data): void {
            if (OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
                OwnerWriteGuard::findOrFailForOwner(Doc::class, $docId);
            }

            $doc = Doc::query()->forOwner()->lockForUpdate()->findOrFail($docId);
            $payment = DocPayment::query()->where('doc_id', $doc->getKey())->lockForUpdate()->findOrFail($paymentId);

            if ($payment->owner_type !== $doc->owner_type || (string) $payment->owner_id !== (string) $doc->owner_id) {
                throw ValidationException::withMessages(['doc_id' => 'Invalid payment record.']);
            }

            foreach (['amount_minor', 'currency', 'payment_method', 'transaction_id', 'status'] as $field) {
                if (array_key_exists($field, $data) && (! is_scalar($data[$field]) && $data[$field] !== null || (string) $data[$field] !== (string) $payment->getRawOriginal($field))) {
                    throw ValidationException::withMessages([$field => 'This field cannot be changed after recording.']);
                }
            }

            $attributes = array_intersect_key($data, array_flip(['reference', 'notes', 'paid_at']));

            foreach (['reference' => 255, 'notes' => 500] as $field => $maximum) {
                if (isset($attributes[$field]) && (! is_string($attributes[$field]) || mb_strlen($attributes[$field]) > $maximum)) {
                    throw ValidationException::withMessages([$field => "Must be a string of at most {$maximum} characters."]);
                }
            }

            if (array_key_exists('paid_at', $attributes)) {
                $date = $attributes['paid_at'];
                if (! $date instanceof DateTimeInterface && (! is_string($date) || mb_trim($date) === '')) {
                    throw ValidationException::withMessages(['paid_at' => 'A valid payment date is required.']);
                }

                try {
                    $attributes['paid_at'] = $date instanceof DateTimeInterface
                        ? CarbonImmutable::instance($date)
                        : CarbonImmutable::parse($date);
                } catch (Throwable) {
                    throw ValidationException::withMessages(['paid_at' => 'A valid payment date is required.']);
                }
            }

            $payment->update($attributes);
        });
    }
}

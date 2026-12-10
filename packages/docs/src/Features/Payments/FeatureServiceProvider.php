<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Payments;

use AIArmada\Docs\Contracts\DocumentPaymentEditor;
use AIArmada\Docs\Contracts\DocumentPaymentRecorder;
use AIArmada\Docs\Features\Payments\Actions\EditDocPayment;
use AIArmada\Docs\Features\Payments\Actions\RecordDocPayment;
use AIArmada\Docs\Features\Payments\Queries\PaymentRelationModelResolver;
use AIArmada\Docs\Runtime\PaymentRelationModel;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(DocumentPaymentRecorder::class, RecordDocPayment::class);
        $app->bind(DocumentPaymentEditor::class, EditDocPayment::class);
        $app->bind(PaymentRelationModel::class, PaymentRelationModelResolver::class);
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Delivery;

use AIArmada\Docs\Contracts\DocumentDeliveryRecords;
use AIArmada\Docs\Contracts\DocumentEmailSender;
use AIArmada\Docs\Contracts\DocumentEmailTemplates;
use AIArmada\Docs\Contracts\DocumentSharing;
use AIArmada\Docs\Features\Delivery\Actions\DeleteDocDeliveryRecords;
use AIArmada\Docs\Features\Delivery\Actions\DocEmailService;
use AIArmada\Docs\Features\Delivery\Actions\ManageDocEmailTemplates;
use AIArmada\Docs\Features\Delivery\Actions\ManageDocShareLinks;
use AIArmada\Docs\Features\Delivery\Queries\DeliveryRelationModelsResolver;
use AIArmada\Docs\Runtime\DeliveryRelationModels;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(DocumentDeliveryRecords::class, DeleteDocDeliveryRecords::class);
        $app->bind(DocumentEmailSender::class, DocEmailService::class);
        $app->bind(DocumentEmailTemplates::class, ManageDocEmailTemplates::class);
        $app->bind(DocumentSharing::class, ManageDocShareLinks::class);
        $app->bind(DeliveryRelationModels::class, DeliveryRelationModelsResolver::class);
    }
}

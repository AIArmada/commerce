<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Actions;

use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Promotions\Events\PromotionCreated;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Promotions\Support\PromotionInputValidator;
use RuntimeException;

final readonly class CreatePromotion
{
    public function __construct(private PromotionInputValidator $validator) {}

    /** @param array<string, mixed> $data */
    public function handle(array $data): Promotion
    {
        $this->assertOwnerContext();
        $this->validator->validate($data);
        unset($data['usage_count'], $data['deactivated_at'], $data['owner_type'], $data['owner_id']);

        $promotion = (new Promotion)->getConnection()->transaction(function () use ($data): Promotion {
            $promotion = new Promotion($data);

            if (! $promotion->save()) {
                throw new RuntimeException('Promotion creation was cancelled.');
            }

            return $promotion;
        });

        PromotionCreated::dispatch($promotion);

        return $promotion;
    }

    private function assertOwnerContext(): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('promotions.owner')->enabled) {
            return;
        }

        $owner = OwnerContext::resolve();

        if ($owner === null && ! OwnerContext::isExplicitGlobal()) {
            throw new NoCurrentOwnerException(
                'Creating promotions requires an owner context or explicit global context. Use OwnerContext::withOwner(...) before calling this action.'
            );
        }
    }
}

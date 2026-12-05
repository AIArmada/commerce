<?php

declare(strict_types=1);

namespace AIArmada\Docs\Database\Factories;

use AIArmada\Docs\Enums\DocApprovalStatus;
use AIArmada\Docs\Features\Approvals\Models\DocApproval;
use AIArmada\Docs\Models\Doc;
use Illuminate\Database\Eloquent\Factories\Factory;

class DocApprovalFactory extends Factory
{
    protected $model = DocApproval::class;

    public function definition(): array
    {
        return [
            'doc_id' => Doc::factory(),
            'requested_by' => $this->faker->uuid(),
            'status' => DocApprovalStatus::Pending,
            'comments' => null,
            'expires_at' => now()->addDays(7),
        ];
    }
}

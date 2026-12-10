<?php

declare(strict_types=1);

namespace AIArmada\Growth\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Growth\Models\Experiment;
use AIArmada\Growth\Queries\ExperimentAssignmentResolver;
use AIArmada\Growth\Queries\ScopeSignalQueryToOwner;
use AIArmada\Growth\Support\ExperimentContextMerger;
use AIArmada\Signals\Features\Ingestion\Api\IngestionApi;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class ProjectExperimentContextIntoSignalProperties
{
    public function __construct(
        private BuildExperimentSignalProperties $buildExperimentSignalProperties,
        private ExperimentAssignmentResolver $assignmentResolver,
        private ExperimentContextMerger $contextMerger,
        private ScopeSignalQueryToOwner $scopeSignalQueryToOwner,
        private IngestionApi $ingestionApi,
    ) {}

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    public function handle(Model $source, Model $trackedProperty, array $properties = []): array
    {
        if (! config('growth.integrations.signals.enabled', true)) {
            return $properties;
        }

        $trackedProperty = $this->resolveTrackedPropertyForCurrentScope($trackedProperty);

        $assignments = $this->assignmentResolver->resolve($source, $trackedProperty);

        if ($assignments->isEmpty()) {
            return $this->contextMerger->merge($source, $properties);
        }

        $contexts = collect($this->buildExperimentSignalProperties->contextsForAssignments($assignments))
            ->unique('experiment_id')
            ->values()
            ->all();

        if ($contexts === []) {
            return $this->contextMerger->merge($source, $properties);
        }

        /** @var array<string, string> $primaryContext */
        $primaryContext = $contexts[0];

        $enrichedContext = array_merge($primaryContext, [
            'experiment_contexts' => $contexts,
        ]);

        return $this->contextMerger->merge($source, array_merge($properties, $enrichedContext));
    }

    private function resolveTrackedPropertyForCurrentScope(Model $trackedProperty): Model
    {
        /** @var class-string<Model> $trackedPropertyModelClass */
        $trackedPropertyModelClass = $this->ingestionApi->trackedPropertyModelClass();
        $trackedPropertyConfig = OwnerScopeConfigFactory::forModelClass($trackedPropertyModelClass);

        if (Experiment::ownerScopeConfig()->enabled || $trackedPropertyConfig->enabled) {
            $owner = OwnerContext::resolve();

            OwnerContext::assertResolvedOrExplicitGlobal(
                $owner,
                'Tracked property is not accessible in the current owner scope.',
            );

            $resolvedTrackedProperty = $this->scopeSignalQueryToOwner
                ->handle(
                    $trackedPropertyModelClass::query(),
                    $owner,
                    $trackedPropertyConfig->includeGlobal,
                )
                ->whereKey((string) $trackedProperty->getKey())
                ->first();

            if ($resolvedTrackedProperty instanceof Model) {
                return $resolvedTrackedProperty;
            }

            throw new AuthorizationException('Tracked property is not accessible in the current owner scope.');
        }

        $resolvedTrackedProperty = $trackedPropertyModelClass::query()
            ->whereKey((string) $trackedProperty->getKey())
            ->first();

        if (! $resolvedTrackedProperty instanceof Model) {
            throw new InvalidArgumentException('Tracked property could not be resolved for signal enrichment.');
        }

        return $resolvedTrackedProperty;
    }
}

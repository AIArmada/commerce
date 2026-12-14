<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\EntryPoints\Http\Controllers;

use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAction;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimDeadlines;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaims;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ConversionEvidenceClaimController extends Controller
{
    public function submit(Request $request, string $scope, ConversionEvidenceClaims $claims, ConversionEvidenceClaimDeadlines $deadlines): JsonResponse
    {
        $data = $request->validate([
            'external_reference' => ['required', 'string', 'max:191'],
            'event_type' => ['required', 'string', 'max:64'],
            'reported_minor' => ['required', 'integer', 'min:0'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'evidence_reference' => ['required', 'string', 'max:191'],
            'submission_reference' => ['required', 'string', 'max:191'],
            'response_deadline' => ['prohibited'],
        ]);

        try {
            $record = $claims->submit(
                $scope,
                $data['external_reference'],
                $data['event_type'],
                (int) $data['reported_minor'],
                $data['currency'],
                $data['evidence_reference'],
                $data['submission_reference'],
                $deadlines->responseDeadline($scope, $data['submission_reference']),
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['claim' => $exception->getMessage()]);
        }

        return response()->json($record);
    }

    public function own(Request $request, string $scope, ConversionEvidenceClaims $claims): JsonResponse
    {
        $data = $request->validate([
            'after_id' => ['nullable', 'uuid'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($claims->listOwn($scope, $data['after_id'] ?? null, (int) ($data['limit'] ?? 50)));
    }

    public function scope(Request $request, string $scope, ConversionEvidenceClaims $claims): JsonResponse
    {
        $data = $request->validate([
            'after_id' => ['nullable', 'uuid'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($claims->listForScope($scope, $data['after_id'] ?? null, (int) ($data['limit'] ?? 50)));
    }

    public function show(string $scope, string $claim, ConversionEvidenceClaims $claims): JsonResponse
    {
        return response()->json($claims->read($scope, $claim));
    }

    public function history(string $scope, string $claim, ConversionEvidenceClaims $claims): JsonResponse
    {
        return response()->json($claims->history($scope, $claim));
    }

    public function transition(Request $request, string $scope, string $claim, ConversionEvidenceClaims $claims, ConversionEvidenceClaimDeadlines $deadlines): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::enum(ConversionEvidenceClaimAction::class)],
            'action_reference' => ['required', 'string', 'max:191'],
            'expected_version' => ['required', 'integer', 'min:1'],
            'evidence_reference' => ['nullable', 'string', 'max:191'],
            'reason_code' => ['nullable', 'string', 'max:64'],
            'appeal_deadline' => ['prohibited'],
        ]);
        $action = ConversionEvidenceClaimAction::from($data['action']);
        $deadline = in_array($action, [ConversionEvidenceClaimAction::Corroborate, ConversionEvidenceClaimAction::Reject], true)
            ? $deadlines->appealDeadline($scope, $claim, $data['action_reference'])
            : null;

        try {
            $record = $claims->transition(
                $scope,
                $claim,
                $action,
                $data['action_reference'],
                (int) $data['expected_version'],
                $data['evidence_reference'] ?? null,
                $data['reason_code'] ?? null,
                $deadline,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['claim' => $exception->getMessage()]);
        }

        return response()->json($record);
    }
}

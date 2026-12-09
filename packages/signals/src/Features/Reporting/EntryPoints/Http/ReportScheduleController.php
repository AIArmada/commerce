<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\EntryPoints\Http;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Reporting\Actions\AdministerReportSchedule;
use AIArmada\Signals\Features\Reporting\Models\SignalReportSchedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ReportScheduleController
{
    public function index(Request $request): JsonResponse
    {
        $requester = $this->authorize($request);
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report scheduling requires an owner context.');
        $rows = SignalReportSchedule::query()->forOwner()->where('requester_type', $requester->getMorphClass())
            ->where('requester_id', (string) $requester->getKey())->orderBy('id')->limit(10)
            ->get(['id', 'saved_report_id', 'tracked_property_id', 'cadence', 'format', 'notification_channel', 'notification_destination', 'next_at', 'is_active', 'last_export_id', 'failure_code']);

        return response()->json(['schedules' => $rows])->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $request, AdministerReportSchedule $schedules): JsonResponse
    {
        $requester = $this->authorize($request);
        $data = $request->validate(['report_id' => ['required', 'uuid'], 'cadence' => ['required', 'in:daily,weekly'], 'format' => ['required', 'in:csv,json'],
            'notification_channel' => ['nullable', 'in:email,slack,webhook', 'required_with:notification_destination'],
            'notification_destination' => ['nullable', 'string', 'max:64', 'required_with:notification_channel'],
        ]);

        try {
            $id = $schedules->create($requester, $data['report_id'], $data['cadence'], $data['format'], $data['notification_channel'] ?? null, $data['notification_destination'] ?? null);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['report_id' => $exception->getMessage()]);
        }

        return response()->json(['id' => $id], 201)->header('Cache-Control', 'private, no-store');
    }

    public function delete(Request $request, string $schedule, AdministerReportSchedule $schedules): Response
    {
        $schedules->delete($this->authorize($request), $schedule);

        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }

    private function authorize(Request $request): Model
    {
        abort_unless(config('signals.http.exports_enabled', false), 404);
        Gate::authorize('signal-report.view');
        Gate::authorize('signal-report.export');
        Gate::authorize('signal-report.schedule');
        $user = $request->user();
        abort_unless($user instanceof Model, 403);

        return $user;
    }
}

<?php

namespace App\Http\Controllers\Cgso;

use App\Http\Controllers\Controller;
use App\Models\Barangay;
use App\Models\Report;
use App\Models\ReportAssignment;
use App\Models\ReportReview;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    /** Applies filter query parameters from the reports filter bar. */
    private function applyReportFilters(Builder $query, Request $request): void
    {
        $search = $request->query('search');
        if ($search) {
            $query->where(function ($inner) use ($search) {
                $inner->where('code', 'like', '%'.$search.'%')
                    ->orWhere('location_text', 'like', '%'.$search.'%')
                    ->orWhereHas('user', function ($userQuery) use ($search) {
                        $userQuery->where('name', 'like', '%'.$search.'%');
                    });
            });
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('category')) {
            $query->where('category', $request->query('category'));
        }
        if ($request->filled('barangay_id')) {
            $query->where('barangay_id', $request->query('barangay_id'));
        }
        if ($request->filled('date')) {
            $query->whereDate('created_at', $request->query('date'));
        } else {
            $period = $request->query('period');
            if ($period === 'weekly') {
                $query->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]);
            } elseif ($period === 'monthly') {
                $query->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()]);
            } elseif ($period === 'yearly') {
                $query->whereBetween('created_at', [now()->startOfYear(), now()->endOfYear()]);
            }
        }

        // Older reports that are in progress but have no responsible collector.
        if ($request->query('needs_collector') === '1') {
            $query->needsCollector();
        }
        // Unreviewed "Not Resolved" feedback for the latest cleanup.
        if ($request->query('feedback') === 'not_resolved') {
            $query->needsFeedbackReview();
        }
    }

    /** Builds map pins for the current page of reports. */
    private function buildReportPins(iterable $reports): array
    {
        $pins = [];
        foreach ($reports as $report) {
            $pins[] = [
                'code' => $report->code,
                'category' => $report->category,
                'status' => $report->status,
                'lat' => (float) $report->lat,
                'lng' => (float) $report->lng,
            ];
        }

        return $pins;
    }

    /** Builds collector labels with truck and today's crew count. */
    private function buildCollectorOptions(iterable $collectors): array
    {
        $collectorOptions = [];
        foreach ($collectors as $collector) {
            if ($collector->truck) {
                $summary = $collector->truck->todayCrewSummary();
                $truckInfo = $collector->truck->label.' — '.$collector->name;
                if ($collector->truck->status === 'Maintenance') {
                    $collectorOptions[$collector->id] = $truckInfo.' (Truck in Maintenance)';
                } else {
                    $presentCount = $summary['present_count'];
                    $regularCount = $summary['regular_count'];
                    $collectorOptions[$collector->id] = $truckInfo
                        .' ('.$presentCount.'/'.$regularCount.' present today)';
                }
            } elseif ($collector->backupTruck) {
                $collectorOptions[$collector->id] = $collector->name
                    .' (Backup for '.$collector->backupTruck->label.')';
            } else {
                $collectorOptions[$collector->id] = $collector->name.' (No truck assigned)';
            }
        }

        return $collectorOptions;
    }

    public function index(Request $request)
    {
        // Validate query filters first to reject malformed input.
        $filters = Validator::make($request->query(), [
            'search' => 'nullable|string|max:100',
            'status' => ['nullable', 'string', Rule::in(Report::STATUSES)],
            'category' => ['nullable', 'string', Rule::in(Report::CATEGORIES)],
            'barangay_id' => 'nullable|integer|min:1',
            'date' => 'nullable|date_format:Y-m-d',
            'period' => 'nullable|in:weekly,monthly,yearly',
            'needs_collector' => 'nullable|in:1',
            'feedback' => 'nullable|in:not_resolved',
        ], [
            'search.string' => 'The search text must be plain text.',
            'date.date_format' => 'The date must look like 2026-11-08.',
            'barangay_id.integer' => 'The barangay filter is not valid.',
        ]);
        if ($filters->fails()) {
            return redirect()->route('cgso.reports')->withErrors($filters);
        }

        $relations = [
            'user',
            'barangay',
            'truck',
            'collector',
            'verifier',
            'logs',
            'assignments.collector',
            'reviews.user',
            'latestSubmission',
            'latestApproval',
        ];
        $query = Report::with($relations)->latest('id');
        $this->applyReportFilters($query, $request);

        // Paginate 15 per page while keeping active filters.
        $reports = $query->paginate(15)->withQueryString();
        $pins = $this->buildReportPins($reports);

        $collectors = User::where('role', 'collector')
            ->where('is_active', true)
            ->with(['truck.crewMembers', 'backupTruck'])
            ->orderBy('name')
            ->get();
        $collectorOptions = $this->buildCollectorOptions($collectors);

        return view('cgso.reports', [
            'reports' => $reports,
            'trucks' => Truck::with('collector')->orderBy('truck_code')->get(),
            'collectors' => $collectors,
            'collectorOptions' => $collectorOptions,
            'barangays' => Barangay::orderBy('name')->get(),
            'pins' => $pins,
        ]);
    }

    /** Validates a report modal form and keeps that modal open on error. */
    private function validateForReport(Request $request, Report $report, array $rules, array $messages = [])
    {
        $validator = Validator::make($request->all(), $rules, $messages);
        if ($validator->fails()) {
            back()->withErrors($validator)->withInput()->with('open', $report->id)->throwResponse();
        }

        return $validator->validated();
    }

    /** Validates the assignment modal form fields for a report. */
    private function validateAssignmentRequest(Request $request, Report $report): array
    {
        $existingTargetDate = null;
        if ($report->target_date) {
            $existingTargetDate = $report->target_date->format('Y-m-d');
        }
        $targetDateRule = 'nullable|date|after_or_equal:today';
        if ($existingTargetDate && $request->input('target_date') === $existingTargetDate) {
            $targetDateRule = 'nullable|date';
        }

        return $this->validateForReport($request, $report, [
            'collector_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where('role', 'collector')->where('is_active', true),
            ],
            'assigned_truck_id' => 'nullable|integer|exists:trucks,id',
            'target_date' => $targetDateRule,
            'instructions' => 'nullable|string|max:500',
            'reason' => 'nullable|string|max:255',
        ], [
            'collector_id.required' => 'Select the collector responsible for this report.',
            'collector_id.exists' => 'The selected person is not an active garbage collector.',
        ]);
    }

    /** Uses selected truck or falls back to collector's active main or backup truck. */
    private function resolveAssignedTruckId(int|string|null $requestedTruckId, User $collector): ?int
    {
        if (! empty($requestedTruckId)) {
            return (int) $requestedTruckId;
        }
        if ($collector->truck && $collector->truck->status !== 'Maintenance') {
            return $collector->truck->id;
        }
        if ($collector->backupTruck && $collector->backupTruck->status !== 'Maintenance') {
            return $collector->backupTruck->id;
        }

        return null;
    }

    /** Assign (or reassign) the responsible collector. Pending -> Assigned. */
    public function assign(Request $request, Report $report)
    {
        // Allow assignment only before cleanup starts, after rejection, or if collector is missing.
        if (! $report->canBeAssigned()) {
            if ($report->status === 'In Progress') {
                $message = $report->code.' is In Progress. '
                    .'The collector cannot be changed while the cleanup is running.';
            } else {
                $message = $report->code.' is '.$report->status.' and cannot be assigned now.';
            }

            return back()->withErrors(['collector_id' => $message])->with('open', $report->id);
        }

        $data = $this->validateAssignmentRequest($request, $report);

        $isReassignment = ($report->collector_id !== null && $report->collector_id != $data['collector_id']);
        if ($isReassignment && empty($data['reason'])) {
            return back()
                ->withErrors(['reason' => 'Please give a reason for changing the collector.'])
                ->withInput()
                ->with('open', $report->id);
        }

        if (! empty($data['assigned_truck_id'])) {
            $truck = Truck::find($data['assigned_truck_id']);
            if ($truck->status === 'Maintenance') {
                return back()
                    ->withErrors(['assigned_truck_id' => $truck->label.' is under maintenance. Choose another truck.'])
                    ->withInput()
                    ->with('open', $report->id);
            }
        }

        $newCollector = User::with(['truck', 'backupTruck'])->find($data['collector_id']);
        $requestedTruckId = null;
        if (isset($data['assigned_truck_id'])) {
            $requestedTruckId = $data['assigned_truck_id'];
        }
        if (empty($requestedTruckId)) {
            if ($newCollector->truck && $newCollector->truck->status === 'Maintenance') {
                $maintTruckErr = $newCollector->truck->label
                    .' is under maintenance. Choose an available truck crew.';

                return back()
                    ->withErrors(['collector_id' => $maintTruckErr])
                    ->withInput()
                    ->with('open', $report->id);
            }
            if (! $newCollector->truck
                && $newCollector->backupTruck
                && $newCollector->backupTruck->status === 'Maintenance'
            ) {
                $maintBackupErr = $newCollector->backupTruck->label
                    .' is under maintenance. Choose an available truck crew.';

                return back()
                    ->withErrors(['collector_id' => $maintBackupErr])
                    ->withInput()
                    ->with('open', $report->id);
            }
        }
        $targetDate = null;
        if (isset($data['target_date'])) {
            $targetDate = $data['target_date'];
        }
        $instructions = null;
        if (isset($data['instructions'])) {
            $instructions = $data['instructions'];
        }
        $reason = null;
        if (isset($data['reason'])) {
            $reason = $data['reason'];
        }

        $assignedTruckId = $this->resolveAssignedTruckId($requestedTruckId, $newCollector);

        $oldCollectorName = null;
        if ($report->collector) {
            $oldCollectorName = $report->collector->name;
        }

        DB::beginTransaction();
        try {
            // Lock row to prevent concurrent assignments.
            $report = Report::lockForUpdate()->find($report->id);
            if (! $report->canBeAssigned()) {
                DB::rollBack();

                $changedErr = $report->code.' changed in the meantime. Please open it again.';

                return back()
                    ->withErrors(['collector_id' => $changedErr])
                    ->with('open', $report->id);
            }
            if ($report->status === 'Pending') {
                $report->status = 'Assigned';
            }
            $report->collector_id = $newCollector->id;
            $report->assigned_truck_id = $assignedTruckId;
            $report->target_date = $targetDate;
            $report->instructions = $instructions;
            $report->assigned_at = now();
            $report->save();

            ReportAssignment::create([
                'report_id' => $report->id,
                'collector_id' => $newCollector->id,
                'truck_id' => $assignedTruckId,
                'assigned_by' => $request->user()->id,
                'target_date' => $targetDate,
                'instructions' => $instructions,
                'reason' => $reason,
            ]);

            if ($isReassignment) {
                $reassignLog = 'Reassigned from '.$oldCollectorName
                    .' to '.$newCollector->name
                    .'. Reason: '.$data['reason'];
                $report->addLog($report->status, $reassignLog);
            } else {
                $report->addLog($report->status, 'Assigned to collector '.$newCollector->name.'.');
            }
            DB::commit();
        } catch (\Exception $error) {
            DB::rollBack();

            return back()
                ->withErrors(['collector_id' => 'The assignment could not be saved. Please try again.'])
                ->with('open', $report->id);
        }

        return back()
            ->with('success', $report->code.' is assigned to '.$newCollector->name.'.')
            ->with('open', $report->id);
    }

    /** For Verification -> Resolved */
    public function approve(Request $request, Report $report)
    {
        if (! $report->canChangeTo('Resolved') || $report->status !== 'For Verification') {
            return back()
                ->withErrors(['report' => $report->code.' is not waiting for verification.'])
                ->with('open', $report->id);
        }

        // Both cleanup photos must exist before the cleanup can be approved.
        $hasBefore = $report->before_photo && file_exists(public_path($report->before_photo));
        $hasAfter = $report->after_photo && file_exists(public_path($report->after_photo));
        if (! $hasBefore || ! $hasAfter) {
            $missingPhotosError = 'The before and after photos are missing, '
                .'so this cleanup cannot be approved.';

            return back()->withErrors(['report' => $missingPhotosError])->with('open', $report->id);
        }

        $data = $this->validateForReport($request, $report, ['remarks' => 'nullable|string|max:500']);

        DB::beginTransaction();
        try {
            $report = Report::lockForUpdate()->find($report->id);
            if ($report->status !== 'For Verification') {
                DB::rollBack();

                return back()
                    ->withErrors(['report' => $report->code.' changed in the meantime. Please open it again.'])
                    ->with('open', $report->id);
            }
            $report->update([
                'status' => 'Resolved',
                'verified_by' => $request->user()->id,
                'verified_at' => now(),
                'rejection_reason' => null,
            ]);
            $remarks = null;
            if (isset($data['remarks']) && trim($data['remarks']) !== '') {
                $remarks = trim($data['remarks']);
            }
            ReportReview::create([
                'report_id' => $report->id,
                'action' => 'Approved',
                'user_id' => $request->user()->id,
                'remarks' => $remarks,
            ]);
            $logMessage = 'Cleanup approved by the CGSO Administrator.';
            if ($remarks !== null) {
                $logMessage = $logMessage.' Remarks: '.$remarks;
            }
            $report->addLog('Resolved', $logMessage);
            DB::commit();
        } catch (\Exception $error) {
            DB::rollBack();

            return back()
                ->withErrors(['report' => 'The approval could not be saved. Please try again.'])
                ->with('open', $report->id);
        }

        return back()->with('success', $report->code.' is now Resolved.');
    }

    /** For Verification -> Reopened (a reason is required) */
    public function reject(Request $request, Report $report)
    {
        if ($report->status !== 'For Verification') {
            return back()
                ->withErrors(['report' => $report->code.' is not waiting for verification.'])
                ->with('open', $report->id);
        }

        $data = $this->validateForReport(
            $request,
            $report,
            ['rejection_reason' => 'required|string|min:5|max:255'],
            ['rejection_reason.required' => 'Please explain why additional cleanup is needed.']
        );

        DB::beginTransaction();
        try {
            $report = Report::lockForUpdate()->find($report->id);
            if ($report->status !== 'For Verification') {
                DB::rollBack();

                return back()
                    ->withErrors(['report' => $report->code.' changed in the meantime. Please open it again.'])
                    ->with('open', $report->id);
            }
            $report->update([
                'status' => 'Reopened',
                'rejection_reason' => $data['rejection_reason'],
                'rejected_at' => now(),
                'verified_by' => $request->user()->id,
                'verified_at' => now(),
            ]);
            ReportReview::create([
                'report_id' => $report->id,
                'action' => 'Rejected',
                'user_id' => $request->user()->id,
                'remarks' => $data['rejection_reason'],
            ]);
            $report->addLog('Reopened', 'Cleanup rejected. Reason: '.$data['rejection_reason']);
            DB::commit();
        } catch (\Exception $error) {
            DB::rollBack();

            return back()
                ->withErrors(['report' => 'The rejection could not be saved. Please try again.'])
                ->with('open', $report->id);
        }

        $reopenedMessage = $report->code
            .' was reopened. The collector can correct the cleanup and submit again.';

        return back()->with('success', $reopenedMessage);
    }

    /** Resolved -> Reopened (CGSO only, e.g., after "Not Resolved" feedback). */
    public function reopen(Request $request, Report $report)
    {
        if ($report->status !== 'Resolved' && $report->status !== 'Not Resolved') {
            return back()
                ->withErrors(['reopen_reason' => 'Only a Resolved or Not Resolved report can be reopened.'])
                ->with('open', $report->id);
        }

        $data = $this->validateForReport(
            $request,
            $report,
            ['reopen_reason' => 'required|string|min:5|max:255'],
            ['reopen_reason.required' => 'Please explain why this report is being reopened.']
        );

        DB::beginTransaction();
        try {
            $report = Report::lockForUpdate()->find($report->id);
            if ($report->status !== 'Resolved' && $report->status !== 'Not Resolved') {
                DB::rollBack();

                return back()
                    ->withErrors(['reopen_reason' => $report->code.' changed in the meantime. Please open it again.'])
                    ->with('open', $report->id);
            }
            $updateData = [
                'status' => 'Reopened',
                'rejection_reason' => $data['reopen_reason'],
                'rejected_at' => now(),
            ];
            if ($report->current_feedback === 'Not Resolved' && ! $report->feedback_reviewed_at) {
                $updateData['feedback_reviewed_at'] = now();
                $updateData['feedback_followup_note'] = 'Report reopened: '.$data['reopen_reason'];
            }
            $report->update($updateData);
            ReportReview::create([
                'report_id' => $report->id,
                'action' => 'Reopened',
                'user_id' => $request->user()->id,
                'remarks' => $data['reopen_reason'],
            ]);
            $report->addLog(
                'Reopened',
                'Report reopened by the CGSO Administrator. Reason: '.$data['reopen_reason']
            );
            DB::commit();
        } catch (\Exception $error) {
            DB::rollBack();

            return back()
                ->withErrors(['reopen_reason' => 'The report could not be reopened. Please try again.'])
                ->with('open', $report->id);
        }

        $message = $report->code.' was reopened and is now "Reopened".';
        if ($report->collector) {
            $message = $message.' '.$report->collector->name
                .' can now press "Resume Cleanup", upload new photos and send it for verification again.';
        } else {
            $message = $message.' Assign a collector below so the cleanup can continue.';
        }

        return back()->with('success', $message)->with('open', $report->id);
    }

    /** Marks "Not Resolved" feedback as reviewed with a follow-up note. */
    public function reviewFeedback(Request $request, Report $report)
    {
        if ($report->current_feedback !== 'Not Resolved') {
            return back()
                ->withErrors(['followup_note' => 'There is no current "Not Resolved" feedback on this report.'])
                ->with('open', $report->id);
        }

        $data = $this->validateForReport(
            $request,
            $report,
            ['followup_note' => 'required|string|max:500'],
            ['followup_note.required' => 'Please write what the CGSO did or decided.']
        );

        // Save review status and log entry together.
        DB::beginTransaction();
        try {
            $locked = Report::lockForUpdate()->find($report->id);
            if ($locked->current_feedback !== 'Not Resolved' || $locked->feedback_reviewed_at) {
                DB::rollBack();
                $feedbackChangedError = 'This feedback was already reviewed or changed. '
                    .'Please open the report again.';

                return back()
                    ->withErrors(['followup_note' => $feedbackChangedError])
                    ->with('open', $report->id);
            }
            $updateData = [
                'feedback_reviewed_at' => now(),
                'feedback_followup_note' => $data['followup_note'],
            ];
            $logMessage = 'CGSO reviewed the resident feedback: '.$data['followup_note'];
            if ($locked->status === 'Not Resolved' && $request->boolean('mark_resolved')) {
                $updateData['status'] = 'Resolved';
                $logMessage = 'CGSO reviewed feedback and marked Resolved: '.$data['followup_note'];
            }
            $locked->update($updateData);
            $locked->addLog($locked->status, $logMessage);
            DB::commit();
        } catch (\Exception $error) {
            DB::rollBack();

            return back()
                ->withErrors(['followup_note' => 'The review could not be saved. Please try again.'])
                ->withInput()
                ->with('open', $report->id);
        }

        return back()
            ->with('success', 'The resident feedback of '.$report->code.' was marked as reviewed.')
            ->with('open', $report->id);
    }
}

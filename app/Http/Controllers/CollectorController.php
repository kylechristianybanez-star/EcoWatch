<?php

namespace App\Http\Controllers;

use App\Models\CollectionArea;
use App\Models\CollectionNote;
use App\Models\Report;
use App\Models\ReportReview;
use App\Models\Truck;
use App\Models\TruckRoute;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CollectorController extends Controller
{
    /** Route IDs scheduled for this truck today. */
    private function routeIdsScheduledToday(Truck $truck)
    {
        $routeIds = [];
        $schedules = $truck->schedules()
            ->where('is_active', true)
            ->whereNotNull('truck_route_id')
            ->get();
        foreach ($schedules as $schedule) {
            if ($schedule->runsToday() && ! in_array($schedule->truck_route_id, $routeIds)) {
                $routeIds[] = $schedule->truck_route_id;
            }
        }

        return $routeIds;
    }

    /** Picks ?route=ID, otherwise a route scheduled today, or the first route. */
    private function pickSelectedRoute(Collection $allRoutes, array $todayRouteIds, int $chosenId): ?TruckRoute
    {
        foreach ($allRoutes as $oneRoute) {
            if ($oneRoute->id === $chosenId) {
                return $oneRoute;
            }
        }
        foreach ($allRoutes as $oneRoute) {
            if (in_array($oneRoute->id, $todayRouteIds)) {
                return $oneRoute;
            }
        }

        return $allRoutes->first();
    }

    /** Computes map data and today's area completion progress. */
    private function calculateRouteProgress(?TruckRoute $route): array
    {
        if (! $route) {
            return [
                'routeMap' => null,
                'areaCount' => 0,
                'doneCount' => 0,
                'progressPercent' => 0,
            ];
        }

        $areaCount = $route->areas->count();
        $doneCount = 0;
        foreach ($route->areas as $area) {
            if ($area->today_status === 'Done') {
                $doneCount++;
            }
        }

        $progressPercent = 0;
        if ($areaCount > 0) {
            $progressPercent = round($doneCount / $areaCount * 100);
        }

        return [
            'routeMap' => $route->toMap(),
            'areaCount' => $areaCount,
            'doneCount' => $doneCount,
            'progressPercent' => $progressPercent,
        ];
    }

    public function dashboard(Request $request)
    {
        $user = $request->user();
        $truck = $user->assignedTruck();
        $isBackupCollector = $truck !== null && (int) $truck->backup_collector_id === (int) $user->id;

        $schedules = collect();
        $allRoutes = collect();
        $todayRouteIds = [];
        $route = null;
        $routeIsToday = false;
        $notes = null;

        if ($truck) {
            $truck->loadMissing(['collector', 'backupCollector', 'crewMembers']);
            $schedules = $truck->schedules()
                ->with(['barangay', 'route'])
                ->where('is_active', true)
                ->get();
            $allRoutes = $truck->routes()->with('barangay')->orderBy('name')->get();
            $todayRouteIds = $this->routeIdsScheduledToday($truck);

            $route = $this->pickSelectedRoute($allRoutes, $todayRouteIds, (int) $request->query('route'));
            if ($route) {
                $route->load(['areas', 'barangay', 'truck']);
                $routeIsToday = in_array($route->id, $todayRouteIds);
            }
            $notes = CollectionNote::with('route')
                ->where(function ($query) use ($user, $truck) {
                    $query->where('user_id', $user->id)
                        ->orWhere('truck_id', $truck->id);
                })
                ->latest('id')
                ->paginate(8, ['*'], 'notes_page')
                ->withQueryString();
        }

        // Reports assigned to this collector or, if logged in as backup, to this truck/lead.
        $reportScope = function ($query) use ($user, $truck, $isBackupCollector) {
            $query->where('collector_id', $user->id);
            if ($isBackupCollector && $truck) {
                $query->orWhere('assigned_truck_id', $truck->id);
                if ($truck->collector_id) {
                    $query->orWhere('collector_id', $truck->collector_id);
                }
            }
        };

        $activeReports = Report::with(['barangay', 'truck', 'latestSubmission'])
            ->where($reportScope)
            ->whereNotIn('status', ['Resolved', 'Closed'])
            ->latest('id')
            ->get();
        $finishedReports = Report::with(['barangay', 'truck', 'latestApproval', 'latestSubmission'])
            ->where($reportScope)
            ->whereIn('status', ['Resolved', 'Closed'])
            ->latest('id')
            ->take(10)
            ->get();

        $crewSummary = null;
        if ($truck) {
            $crewSummary = $truck->todayCrewSummary();
        }
        $isMainDriverAbsent = false;
        if ($truck && ! $isBackupCollector && $truck->driverStatusForDate() === 'Absent') {
            $isMainDriverAbsent = true;
        }
        $progress = $this->calculateRouteProgress($route);

        return view('collector.dashboard', [
            'truck' => $truck,
            'isBackupCollector' => $isBackupCollector,
            'isMainDriverAbsent' => $isMainDriverAbsent,
            'crewSummary' => $crewSummary,
            'schedules' => $schedules,
            'allRoutes' => $allRoutes,
            'todayRouteIds' => $todayRouteIds,
            'route' => $route,
            'routeIsToday' => $routeIsToday,
            'routeMap' => $progress['routeMap'],
            'areaCount' => $progress['areaCount'],
            'doneCount' => $progress['doneCount'],
            'progressPercent' => $progress['progressPercent'],
            'notes' => $notes,
            'activeReports' => $activeReports,
            'finishedReports' => $finishedReports,
        ]);
    }

    /** Assigned (or Reopened) -> In Progress */
    public function startCleanup(Request $request, Report $report)
    {
        $user = $request->user();
        if (! $user->canHandleReport($report)) {
            abort(403);
        }

        DB::beginTransaction();
        try {
            // Lock row to prevent concurrent status updates.
            $locked = Report::lockForUpdate()->find($report->id);
            if (! $locked->canChangeTo('In Progress')) {
                DB::rollBack();
                $statusError = $report->code.' cannot be started because its status is '.$locked->status.'.';

                return back()->withErrors(['report' => $statusError]);
            }

            $wasReopened = ($locked->status === 'Reopened');
            $isBackup = (int) $locked->collector_id !== (int) $user->id;
            $locked->status = 'In Progress';
            if (! $wasReopened) {
                $locked->started_at = now();
            }
            $locked->save();

            if ($isBackup) {
                $actionText = 'started';
                if ($wasReopened) {
                    $actionText = 'resumed';
                }
                $locked->addLog('In Progress', 'Backup collector '.$user->name.' '.$actionText.' the cleanup.');
            } elseif ($wasReopened) {
                $locked->addLog('In Progress', 'Collector resumed the cleanup after the report was reopened.');
            } else {
                $locked->addLog('In Progress', 'Collector started the cleanup.');
            }
            DB::commit();
        } catch (\Exception $error) {
            DB::rollBack();

            return back()->withErrors(['report' => 'The cleanup could not be started. Please try again.']);
        }

        return back()->with('success', $report->code.' is now In Progress.');
    }

    /** Uploads cleanup photos and moves report to For Verification. */
    public function submitEvidence(Request $request, Report $report)
    {
        $user = $request->user();
        if (! $user->canHandleReport($report)) {
            abort(403);
        }

        if (! $report->canChangeTo('For Verification')) {
            $progressError = $report->code.' is not in progress, so evidence cannot be submitted.';

            return back()->withErrors(['report' => $progressError]);
        }

        $data = $request->validate([
            'before_photo' => 'required|'.self::PHOTO_RULE,
            'after_photo' => 'required|'.self::PHOTO_RULE,
            'remarks' => 'nullable|string|max:500',
        ], [
            'before_photo.required' => 'Please upload the before photo.',
            'after_photo.required' => 'Please upload the after photo.',
        ]);

        $beforePath = null;
        $afterPath = null;
        DB::beginTransaction();
        try {
            $locked = Report::lockForUpdate()->find($report->id);
            if (! $user->canHandleReport($locked) || ! $locked->canChangeTo('For Verification')) {
                DB::rollBack();
                $changedError = $report->code.' changed in the meantime, so the evidence was not saved.';

                return back()->withErrors(['report' => $changedError]);
            }

            // Save photos only after status check passes.
            $beforePath = $this->storePhoto($request->file('before_photo'), 'cleanup');
            $afterPath = $this->storePhoto($request->file('after_photo'), 'cleanup');

            $remarks = null;
            if (isset($data['remarks'])) {
                $remarks = $data['remarks'];
            }

            $isBackup = (int) $locked->collector_id !== (int) $user->id;
            $locked->update([
                'status' => 'For Verification',
                'before_photo' => $beforePath,
                'after_photo' => $afterPath,
                'collector_remarks' => $remarks,
                'submitted_at' => now(),
            ]);
            ReportReview::create([
                'report_id' => $locked->id,
                'action' => 'Submitted',
                'user_id' => $user->id,
                'remarks' => $remarks,
                'before_photo' => $beforePath,
                'after_photo' => $afterPath,
            ]);
            if ($isBackup) {
                $submitLog = 'Cleanup submitted by backup collector '.$user->name
                    .'. Waiting for the CGSO Administrator to verify.';
            } else {
                $submitLog = 'Cleanup submitted. Waiting for the CGSO Administrator to verify.';
            }
            $locked->addLog('For Verification', $submitLog);
            DB::commit();
        } catch (\Exception $error) {
            DB::rollBack();
            $this->deletePhoto($beforePath);
            $this->deletePhoto($afterPath);

            return back()->withErrors(['report' => 'The cleanup evidence could not be saved. Please try again.']);
        }

        return back()->with('success', $report->code.' was sent to the CGSO Administrator for verification.');
    }

    public function updateArea(Request $request, CollectionArea $area)
    {
        $truck = $request->user()->assignedTruck();
        // Street must belong to a valid route on this collector's truck.
        $areaRoute = $area->route;
        if (! $truck || ! $areaRoute || $areaRoute->truck_id !== $truck->id) {
            abort(403);
        }

        $data = $request->validate(['status' => 'required|in:'.implode(',', CollectionArea::STATUSES)]);

        // Block updates while the truck is in Maintenance.
        if ($truck->status === 'Maintenance') {
            $maintenanceError = $truck->label.' is under maintenance. '
                .'Collection updates are disabled until the CGSO sets the truck to Available.';

            return back()->withErrors(['status' => $maintenanceError]);
        }

        // Only routes scheduled today can be updated.
        $todayRouteIds = $this->routeIdsScheduledToday($truck);
        if (! in_array($area->truck_route_id, $todayRouteIds)) {
            $notScheduledError = $areaRoute->name.' is not scheduled today, so its progress cannot be changed.';

            return back()->withErrors(['status' => $notScheduledError]);
        }

        if (! $area->canChangeTo($data['status'])) {
            $transitionError = $area->name.' cannot change from '.$area->today_status.' to '.$data['status'].'.';

            return back()->withErrors(['status' => $transitionError]);
        }

        $area->update(['status' => $data['status'], 'status_date' => now()->toDateString()]);
        $this->updateTruckStatus($truck, $todayRouteIds);

        return back()->with('success', $area->name.': '.$data['status']);
    }

    /** Syncs truck status (On Route / Available) with today's route progress. */
    private function updateTruckStatus(Truck $truck, array $todayRouteIds)
    {
        $areas = CollectionArea::whereIn('truck_route_id', $todayRouteIds)->get();

        $collectingCount = 0;
        $doneCount = 0;
        foreach ($areas as $oneArea) {
            if ($oneArea->today_status === 'Collecting') {
                $collectingCount++;
            }
            if ($oneArea->today_status === 'Done') {
                $doneCount++;
            }
        }

        if ($collectingCount > 0) {
            $truck->update(['status' => 'On Route']);
        } elseif ($areas->count() > 0 && $doneCount === $areas->count()) {
            $truck->update(['status' => 'Available']);
        } elseif ($doneCount > 0) {
            $truck->update(['status' => 'On Route']);
        } else {
            $truck->update(['status' => 'Available']);
        }
    }

    public function addNote(Request $request)
    {
        $user = $request->user();
        $truck = $user->assignedTruck();
        if (! $truck) {
            abort(403, 'No truck is assigned to you yet.');
        }

        $data = $request->validate([
            'truck_route_id' => 'nullable|integer',
            'note' => 'required|string|max:255',
            'photo' => 'nullable|'.self::PHOTO_RULE,
        ]);

        // Route must belong to this collector's truck.
        $routeId = null;
        $routeName = null;
        $barangayName = null;
        if (! empty($data['truck_route_id'])) {
            $route = TruckRoute::where('id', $data['truck_route_id'])
                ->where('truck_id', $truck->id)
                ->first();
            if (! $route) {
                abort(403, 'That route is not assigned to your truck.');
            }
            $routeId = $route->id;
            $routeName = $route->name;
            $barangayName = null;
            if ($route->barangay) {
                $barangayName = $route->barangay->name;
            }
        } elseif ($truck->routes()->exists()) {
            return back()->withInput()->withErrors(['truck_route_id' => 'Please choose the route this note is about.']);
        }

        $photoPath = $this->storePhoto($request->file('photo'), 'notes');
        try {
            CollectionNote::create([
                'truck_id' => $truck->id,
                'truck_route_id' => $routeId,
                'user_id' => $user->id,
                'note' => $data['note'],
                'photo_path' => $photoPath,
                // Snapshot truck and route details on the note.
                'truck_label' => $truck->label,
                'route_name' => $routeName,
                'barangay_name' => $barangayName,
            ]);
        } catch (\Exception $error) {
            $this->deletePhoto($photoPath);

            return back()->withInput()->withErrors(['note' => 'The note could not be saved. Please try again.']);
        }

        return back()->with('success', 'Collection note added.');
    }
}

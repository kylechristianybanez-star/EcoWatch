<?php

namespace App\Http\Controllers\Cgso;

use App\Http\Controllers\Controller;
use App\Models\CollectionNote;
use App\Models\CrewDailyDeployment;
use App\Models\Truck;
use App\Models\TruckCrewMember;
use App\Models\TruckRoute;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Monitors route progress, daily crew deployment, and collector notes. */
class CollectionController extends Controller
{
    public function index(Request $request)
    {
        $today = now()->toDateString();
        $routes = TruckRoute::with(['truck.collector', 'barangay', 'areas'])->get();

        $noteTruckId = '';
        $noteDate = '';
        $notesQuery = CollectionNote::with(['user', 'truck', 'route'])->latest('id');
        if ($request->filled('note_truck_id') && is_numeric($request->query('note_truck_id'))) {
            $noteTruckId = (int) $request->query('note_truck_id');
            $notesQuery->where('truck_id', $noteTruckId);
        }
        $rawNoteDate = $request->query('note_date');
        if (is_string($rawNoteDate) && $rawNoteDate !== '') {
            try {
                $parsedDate = Carbon::createFromFormat('Y-m-d', $rawNoteDate);
                if ($parsedDate && $parsedDate->format('Y-m-d') === $rawNoteDate) {
                    $noteDate = $rawNoteDate;
                    $notesQuery->whereDate('created_at', $noteDate);
                }
            } catch (\Exception $error) {
                $noteDate = '';
            }
        }
        $notes = $notesQuery->paginate(15)->withQueryString();

        $trucks = Truck::with(['collector', 'backupCollector', 'crewMembers'])
            ->orderBy('truck_code')
            ->get();
        $availableTrucks = Truck::where('status', '!=', 'Maintenance')
            ->orderBy('truck_code')
            ->get();

        $crewSummaries = [];
        foreach ($trucks as $truck) {
            $crewSummaries[$truck->id] = $truck->todayCrewSummary($today);
        }

        $todayDeployments = CrewDailyDeployment::whereDate('work_date', $today)->get();
        $deploymentsByMember = [];
        foreach ($todayDeployments as $deployment) {
            $deploymentsByMember[$deployment->truck_crew_member_id] = $deployment;
        }

        return view('cgso.collections', [
            'routes' => $routes,
            'notes' => $notes,
            'noteTruckId' => $noteTruckId,
            'noteDate' => $noteDate,
            'trucks' => $trucks,
            'availableTrucks' => $availableTrucks,
            'crewSummaries' => $crewSummaries,
            'deploymentsByMember' => $deploymentsByMember,
            'todayLabel' => now()->format('M j, Y'),
        ]);
    }

    /** Updates a crew member's attendance or temporary truck for today. */
    public function updateCrewDeployment(Request $request, TruckCrewMember $crewMember)
    {
        $data = $request->validate([
            'status' => 'required|in:'.implode(',', CrewDailyDeployment::STATUSES),
            'assigned_truck_id' => 'nullable|integer|exists:trucks,id',
        ]);

        $today = now()->toDateString();

        $deployment = CrewDailyDeployment::where('truck_crew_member_id', $crewMember->id)
            ->whereDate('work_date', $today)
            ->first();
        if (! $deployment) {
            $deployment = new CrewDailyDeployment([
                'truck_crew_member_id' => $crewMember->id,
                'work_date' => $today,
            ]);
        }

        if ($data['status'] === 'Absent') {
            $deployment->status = 'Absent';
            $deployment->assigned_truck_id = null;
            $deployment->save();

            return back()->with('success', $crewMember->name.' marked Absent for today.');
        }

        $targetTruckId = (int) $crewMember->truck_id;
        if (! empty($data['assigned_truck_id'])) {
            $targetTruckId = (int) $data['assigned_truck_id'];
        }

        $targetTruck = Truck::find($targetTruckId);
        if (! $targetTruck || $targetTruck->status === 'Maintenance') {
            $label = 'That truck';
            if ($targetTruck) {
                $label = $targetTruck->label;
            }

            return back()->withErrors([
                'crew' => $label.' is under maintenance and cannot receive crew today.',
            ]);
        }

        $deployment->status = 'Present';
        $deployment->assigned_truck_id = $targetTruck->id;
        $deployment->save();

        if ((int) $targetTruck->id !== (int) $crewMember->truck_id) {
            return back()->with('success', $crewMember->name.' is covering '.$targetTruck->label.' for today.');
        }

        return back()->with('success', $crewMember->name.' is Present on '.$targetTruck->label.' today.');
    }

    /** Marks a truck's driver and regular crew Present today. */
    public function markTruckAllPresent(Truck $truck)
    {
        if ($truck->status === 'Maintenance') {
            return back()->withErrors([
                'crew' => $truck->label.' is under maintenance and cannot be marked all present.',
            ]);
        }

        $today = now()->toDateString();
        if ($truck->collector_id) {
            $truck->update(['driver_status' => 'Present', 'driver_status_date' => $today]);
        }

        $members = $truck->crewMembers()->get();
        foreach ($members as $member) {
            $deployment = CrewDailyDeployment::where('truck_crew_member_id', $member->id)
                ->whereDate('work_date', $today)
                ->first();
            if (! $deployment) {
                $deployment = new CrewDailyDeployment([
                    'truck_crew_member_id' => $member->id,
                    'work_date' => $today,
                ]);
            }
            $deployment->status = 'Present';
            $deployment->assigned_truck_id = $truck->id;
            $deployment->save();
        }

        return back()->with('success', 'All regular crew of '.$truck->label.' are marked Present today.');
    }

    /** Marks a truck's main driver Present or Absent for today. */
    public function updateDriverStatus(Request $request, Truck $truck)
    {
        $data = $request->validate([
            'status' => 'required|in:'.implode(',', CrewDailyDeployment::STATUSES),
        ]);

        if (! $truck->collector) {
            return back()->withErrors([
                'crew' => $truck->label.' has no driver assigned yet.',
            ]);
        }

        $truck->update([
            'driver_status' => $data['status'],
            'driver_status_date' => now()->toDateString(),
        ]);

        if ($data['status'] === 'Absent') {
            if ($truck->backupCollector) {
                $backupMsg = $truck->collector->name.' marked Absent on '.$truck->label
                    .'. Backup '.$truck->backupCollector->name.' can operate today.';

                return back()->with('success', $backupMsg);
            }

            $noBackupMsg = $truck->collector->name.' marked Absent on '.$truck->label
                .'. Assign a backup collector so the truck has a driver today.';

            return back()->with('success', $noBackupMsg);
        }

        return back()->with('success', $truck->collector->name.' is Present on '.$truck->label.' today.');
    }
}

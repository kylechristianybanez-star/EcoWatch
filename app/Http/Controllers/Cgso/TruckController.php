<?php

namespace App\Http\Controllers\Cgso;

use App\Http\Controllers\Controller;
use App\Models\CrewDailyDeployment;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TruckController extends Controller
{
    private const MESSAGES = [
        'truck_code.regex' => 'Truck code must look like TRUCK-001.',
        'truck_code.unique' => 'That truck code is already used.',
        'collector_id.unique' => 'That collector is already assigned to another truck.',
        'backup_collector_id.unique' => 'That collector is already assigned as backup on another truck.',
    ];

    public function index()
    {
        // The next free truck code, for example TRUCK-006.
        $highestNumber = 0;
        foreach (Truck::all() as $truck) {
            $number = Truck::codeNumber($truck->truck_code);
            if ($number > $highestNumber) {
                $highestNumber = $number;
            }
        }
        $nextCode = 'TRUCK-'.str_pad((string) ($highestNumber + 1), 3, '0', STR_PAD_LEFT);

        return view('cgso.trucks', [
            'trucks' => Truck::with(['collector', 'backupCollector', 'crewMembers'])
                ->orderBy('truck_code')
                ->get(),
            'collectors' => User::where('role', 'collector')
                ->where('is_active', true)
                ->orderBy('name')
                ->get(),
            'nextCode' => $nextCode,
            'newTruck' => new Truck,
        ]);
    }

    private function rules(?int $truckId = null)
    {
        $statusRule = 'required|in:'.implode(',', Truck::STATUSES);
        if ($truckId !== null) {
            $statusRule = 'sometimes|in:'.implode(',', Truck::STATUSES);
        }

        return [
            'truck_code' => [
                'required',
                'regex:/^TRUCK-\d{3}$/',
                Rule::unique('trucks', 'truck_code')->ignore($truckId),
            ],
            'plate_number' => [
                'required',
                'string',
                'max:20',
                Rule::unique('trucks', 'plate_number')->ignore($truckId),
            ],
            'capacity_tons' => 'required|numeric|min:0|max:99',
            'status' => $statusRule,
            'collector_id' => [
                'nullable',
                Rule::exists('users', 'id')->where('role', 'collector')->where('is_active', true),
                Rule::unique('trucks', 'collector_id')->ignore($truckId),
            ],
            'backup_collector_id' => [
                'nullable',
                Rule::exists('users', 'id')->where('role', 'collector')->where('is_active', true),
                Rule::unique('trucks', 'backup_collector_id')->ignore($truckId),
            ],
            'crew_names' => 'nullable|array|max:'.Truck::MAX_CREW_HELPERS,
            'crew_names.*' => 'nullable|string|max:100',
        ];
    }

    /** Prevents assigning the same collector as main driver and backup. */
    private function checkBackupConflicts(array $data, ?int $truckId = null): void
    {
        $driverId = null;
        if (! empty($data['collector_id'])) {
            $driverId = (int) $data['collector_id'];
        }
        $backupId = null;
        if (! empty($data['backup_collector_id'])) {
            $backupId = (int) $data['backup_collector_id'];
        }

        if ($driverId && $backupId && $driverId === $backupId) {
            back()
                ->withErrors(['backup_collector_id' => 'The backup collector must be different from the main driver.'])
                ->withInput()
                ->throwResponse();
        }

        if ($driverId) {
            $driverBackupQuery = Truck::where('backup_collector_id', $driverId);
            if ($truckId !== null) {
                $driverBackupQuery->where('id', '!=', $truckId);
            }
            if ($driverBackupQuery->exists()) {
                back()
                    ->withErrors(['collector_id' => 'That collector is already assigned as backup on another truck.'])
                    ->withInput()
                    ->throwResponse();
            }
        }

        if ($backupId) {
            $backupDriverQuery = Truck::where('collector_id', $backupId);
            if ($truckId !== null) {
                $backupDriverQuery->where('id', '!=', $truckId);
            }
            if ($backupDriverQuery->exists()) {
                $backupDriverErr = 'That collector is already the main driver of another truck.';

                back()
                    ->withErrors(['backup_collector_id' => $backupDriverErr])
                    ->withInput()
                    ->throwResponse();
            }
        }
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules(), self::MESSAGES);
        unset($data['crew_names']);
        $this->checkBackupConflicts($data);

        // Pick the first unused map color for the new truck.
        $usedColors = Truck::pluck('color')->all();
        $data['color'] = Truck::COLORS[Truck::count() % count(Truck::COLORS)];
        foreach (Truck::COLORS as $color) {
            if (! in_array($color, $usedColors)) {
                $data['color'] = $color;
                break;
            }
        }

        $truck = Truck::create($data);
        if ($request->has('crew_names')) {
            $this->syncCrewMembers($truck, $request->input('crew_names', []));
        }

        return back()->with('success', $truck->label.' added.');
    }

    public function update(Request $request, Truck $truck)
    {
        $data = $request->validate($this->rules($truck->id), self::MESSAGES);
        unset($data['crew_names']);
        $this->checkBackupConflicts($data, $truck->id);
        $truck->update($data);
        if ($request->has('crew_names')) {
            $this->syncCrewMembers($truck, $request->input('crew_names', []));
        }

        return back()->with('success', $truck->label.' updated.');
    }

    /** Syncs up to 4 regular crew helpers while keeping past logs. */
    private function syncCrewMembers(Truck $truck, mixed $rawNames): void
    {
        if (! is_array($rawNames)) {
            return;
        }

        $cleanNames = [];
        foreach ($rawNames as $rawName) {
            if (! is_string($rawName)) {
                continue;
            }
            $name = trim($rawName);
            if ($name !== '' && ! in_array($name, $cleanNames)) {
                $cleanNames[] = $name;
            }
            if (count($cleanNames) >= Truck::MAX_CREW_HELPERS) {
                break;
            }
        }

        $existing = $truck->crewMembers()->get();
        foreach ($cleanNames as $index => $name) {
            if (isset($existing[$index])) {
                $existing[$index]->update(['name' => $name, 'is_active' => true]);
            } else {
                $truck->crewMembers()->create(['name' => $name, 'is_active' => true]);
            }
        }

        for ($i = count($cleanNames); $i < $existing->count(); $i++) {
            $extra = $existing[$i];
            if ($extra->deployments()->exists()) {
                $extra->update(['is_active' => false]);
            } else {
                $extra->delete();
            }
        }
    }

    public function status(Request $request, Truck $truck)
    {
        $data = $request->validate(['status' => 'required|in:'.implode(',', Truck::STATUSES)]);
        $truck->update($data);
        if ($truck->status === 'Maintenance') {
            // Return any helpers temporarily covering this truck back to their regular trucks.
            CrewDailyDeployment::whereDate('work_date', now()->toDateString())
                ->where('assigned_truck_id', $truck->id)
                ->delete();

            $maintenanceMessage = $truck->label.' is now under maintenance. '
                .'Its schedules show "Service interrupted" to the public and collection updates are disabled.';

            return back()->with('success', $maintenanceMessage);
        }

        return back()->with('success', $truck->label.' is now '.$truck->status.'.');
    }

    /** Deletes a truck only when no routes, schedules, notes, or reports depend on it. */
    public function destroy(Truck $truck)
    {
        $label = $truck->label;

        $linked = $truck->linkedRecordCounts();
        if (count($linked) > 0) {
            $parts = [];
            foreach ($linked as $name => $count) {
                $parts[] = $count.' '.Str::plural($name, $count);
            }

            $deleteError = $label.' cannot be deleted because it still has '.implode(', ', $parts)
                .'. Move its routes and schedules to another truck in Route Assignment first. '
                .'Notes and report history stay with the truck, '
                .'so set the truck to Maintenance instead of deleting it.';

            return back()->withErrors(['truck' => $deleteError]);
        }

        try {
            $truck->delete();
        } catch (QueryException $error) {
            // Blocked by foreign-key constraint if linked concurrently.
            return back()->withErrors(['truck' => $label.' could not be deleted because other records still use it.']);
        }

        return back()->with('success', $label.' deleted.');
    }
}

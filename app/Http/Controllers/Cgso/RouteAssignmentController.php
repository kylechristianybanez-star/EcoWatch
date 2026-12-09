<?php

namespace App\Http\Controllers\Cgso;

use App\Http\Controllers\Controller;
use App\Models\Barangay;
use App\Models\Schedule;
use App\Models\Truck;
use App\Models\TruckRoute;
use App\Support\FormInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;

/** Manages truck routes (path + streets) and keeps linked schedules in sync. */
class RouteAssignmentController extends Controller
{
    private const MAX_POINTS = 500;

    private const MAX_STREETS = 50;

    public function index(?TruckRoute $route = null)
    {
        // List all routes for cleanup, but draw only valid routes on the map.
        $routes = TruckRoute::with(['truck.collector', 'barangay', 'schedules', 'areas'])->get();
        if ($route) {
            $route->load(['areas', 'schedules.barangay']);
        }

        $mapRoutes = TruckRoute::toMapList($routes);

        // Sanitize old form values after validation errors.
        $pageData = ['routes' => $mapRoutes, 'currentId' => null, 'path' => [], 'streets' => []];
        if (Session::hasOldInput('path')) {
            $pageData['path'] = FormInput::path(old('path'));
        } elseif ($route && is_array($route->path)) {
            $pageData['path'] = FormInput::path(json_encode($route->path));
        }
        if (Session::hasOldInput('streets')) {
            $pageData['streets'] = FormInput::streets(old('streets'));
        } elseif ($route) {
            $pageData['streets'] = $route->areas->pluck('name')->all();
        }
        if ($route) {
            $pageData['currentId'] = $route->id;
        }

        return view('cgso.routes', [
            'route' => $route,
            'routes' => $routes,
            'pageData' => $pageData,
            'trucks' => Truck::with('collector')->orderBy('truck_code')->get(),
            'barangays' => Barangay::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $route = $this->save($request, new TruckRoute);

        return redirect()
            ->route('cgso.routes.edit', $route)
            ->with('success', $route->name.' saved. Add its collection schedule on the Schedules page.');
    }

    public function update(Request $request, TruckRoute $route)
    {
        $this->save($request, $route);

        return redirect()
            ->route('cgso.routes.edit', $route)
            ->with('success', $route->name.' updated.');
    }

    public function destroy(TruckRoute $route)
    {
        $route->delete();

        return redirect()
            ->route('cgso.routes')
            ->with('success', 'Route deleted. Its schedules were kept without a drawn path.');
    }

    /** Sends the user back to the form with one error message. */
    private function fail(string $field, string $message)
    {
        back()->withErrors([$field => $message])->withInput()->throwResponse();
    }

    /** Parses drawn path JSON and checks lat/lng bounds. */
    private function readPath(string $json)
    {
        $points = json_decode($json, true);
        if (! is_array($points)) {
            $this->fail('path', 'The drawn route is not valid. Please draw it again.');
        }
        if (count($points) === 1) {
            $this->fail('path', 'A route needs at least 2 points. Click one more point or clear the route.');
        }
        if (count($points) > self::MAX_POINTS) {
            $this->fail('path', 'The route has too many points (maximum '.self::MAX_POINTS.').');
        }

        $cleanPath = [];
        foreach ($points as $point) {
            $isPair = is_array($point)
                && count($point) === 2
                && array_key_exists(0, $point)
                && array_key_exists(1, $point);
            if (! $isPair || ! is_numeric($point[0]) || ! is_numeric($point[1])) {
                $this->fail('path', 'Every route point must be a latitude and longitude pair.');
            }
            $latitude = (float) $point[0];
            $longitude = (float) $point[1];
            if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
                $this->fail('path', 'A route point is outside the valid latitude/longitude range.');
            }
            $cleanPath[] = [round($latitude, 6), round($longitude, 6)];
        }

        return $cleanPath;
    }

    /** Parses street names JSON (1–80 chars, unique). */
    private function readStreets(string $json)
    {
        $names = json_decode($json, true);
        if (! is_array($names)) {
            $this->fail('streets', 'The street list is not valid. Please add the streets again.');
        }
        if (count($names) > self::MAX_STREETS) {
            $this->fail('streets', 'Too many streets (maximum '.self::MAX_STREETS.').');
        }

        $cleanNames = [];
        foreach ($names as $name) {
            if (! is_string($name)) {
                $this->fail('streets', 'Every street name must be text.');
            }
            $name = trim($name);
            if ($name === '' || mb_strlen($name) > 80) {
                $this->fail('streets', 'Street names must be 1 to 80 characters long.');
            }
            if (in_array($name, $cleanNames)) {
                $this->fail('streets', 'The street "'.$name.'" is listed twice.');
            }
            $cleanNames[] = $name;
        }

        return $cleanNames;
    }

    /** Checks linked schedules for conflicts when changing a route's truck. */
    private function ensureNoLinkedScheduleConflicts(
        TruckRoute $route,
        iterable $linkedSchedules,
        int $newTruckId
    ): void {
        if (! $route->exists || (int) $route->truck_id === $newTruckId) {
            return;
        }

        foreach ($linkedSchedules as $linkedSchedule) {
            if (! $linkedSchedule->is_active || ! $linkedSchedule->pickup_time) {
                continue;
            }
            $conflict = Schedule::findConflict(
                $newTruckId,
                $linkedSchedule->pickup_time,
                $linkedSchedule->days,
                $linkedSchedule->id
            );
            if ($conflict) {
                $truckConflictMessage = 'The new truck already has a schedule at '
                    .$conflict->pickup_time_label
                    .' on the same day ('.$conflict->barangay_name.'). The route was not changed.';
                $this->fail('truck_id', $truckConflictMessage);
            }
        }
    }

    private function save(Request $request, TruckRoute $route)
    {
        // Ensure truck_id is scalar before building the unique rule.
        $truckIdForRule = $request->input('truck_id');
        if (! is_scalar($truckIdForRule)) {
            $truckIdForRule = null;
        }

        $rules = [
            'truck_id' => 'required|integer|exists:trucks,id',
            'name' => [
                'required',
                'string',
                'max:40',
                Rule::unique('truck_routes', 'name')
                    ->where('truck_id', $truckIdForRule)
                    ->ignore($route->id),
            ],
            'barangay_id' => 'required|integer|exists:barangays,id',
            'path' => 'nullable|string|max:60000',
            'streets' => 'nullable|string|max:10000',
        ];
        $data = $request->validate($rules, [
            'truck_id.required' => 'Choose a truck for this route.',
            'truck_id.exists' => 'The selected truck no longer exists. Choose another truck.',
            'barangay_id.required' => 'Choose a barangay for this route.',
        ]);

        // Blank path/streets keeps existing data; "[]" clears them.
        $path = null;
        if (isset($data['path']) && trim($data['path']) !== '') {
            $path = $this->readPath($data['path']);
        } elseif (! $route->exists) {
            $path = [];
        }
        $streets = null;
        if (isset($data['streets']) && trim($data['streets']) !== '') {
            $streets = $this->readStreets($data['streets']);
        } elseif (! $route->exists) {
            $streets = [];
        }

        // Check linked schedule conflicts before saving truck changes.
        $linkedSchedules = collect();
        if ($route->exists) {
            $linkedSchedules = $route->schedules()->get();
        }
        $this->ensureNoLinkedScheduleConflicts($route, $linkedSchedules, (int) $data['truck_id']);

        DB::beginTransaction();
        try {
            $route->fill([
                'truck_id' => $data['truck_id'],
                'barangay_id' => $data['barangay_id'],
                'name' => $data['name'],
            ]);
            if ($path !== null) {
                $route->path = $path;
            }
            $route->save();

            // Sync streets while preserving progress on existing ones.
            if ($streets !== null) {
                $route->areas()->whereNotIn('name', $streets)->delete();
                foreach ($streets as $position => $streetName) {
                    $route->areas()->updateOrCreate(['name' => $streetName], ['sort' => $position]);
                }
            }

            // Keep linked schedules aligned with the route's truck and barangay.
            foreach ($linkedSchedules as $linkedSchedule) {
                $linkedSchedule->update([
                    'truck_id' => $data['truck_id'],
                    'barangay_id' => $data['barangay_id'],
                ]);
            }

            DB::commit();
        } catch (\Exception $error) {
            DB::rollBack();
            $this->fail('name', 'The route could not be saved. Please try again.');
        }

        return $route;
    }
}

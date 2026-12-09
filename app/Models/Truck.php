<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Truck extends Model
{
    public const STATUSES = ['Available', 'On Route', 'Maintenance'];

    public const MAX_CREW_HELPERS = 4;

    public const COLORS = [
        '#2F9E44',
        '#1971C2',
        '#E8590C',
        '#9C36B5',
        '#E03131',
        '#1E9E8A',
        '#E0A030',
    ];

    protected $fillable = [
        'truck_code',
        'plate_number',
        'capacity_tons',
        'status',
        'color',
        'collector_id',
        'backup_collector_id',
        'driver_status',
        'driver_status_date',
    ];

    protected $casts = [
        'driver_status_date' => 'date',
    ];

    public function collector()
    {
        return $this->belongsTo(User::class, 'collector_id');
    }

    public function backupCollector()
    {
        return $this->belongsTo(User::class, 'backup_collector_id');
    }

    public function crewMembers()
    {
        return $this->hasMany(TruckCrewMember::class)
            ->where('is_active', true)
            ->orderBy('id');
    }

    public function routes()
    {
        return $this->hasMany(TruckRoute::class);
    }

    public function schedules()
    {
        return $this->hasMany(Schedule::class);
    }

    /** Linked record counts blocking deletion (routes, schedules, notes, reports). */
    public function linkedRecordCounts()
    {
        $counts = [
            'route' => TruckRoute::where('truck_id', $this->id)->count(),
            'schedule' => Schedule::where('truck_id', $this->id)->count(),
            'collection note' => CollectionNote::where('truck_id', $this->id)->count(),
            'report' => Report::where('assigned_truck_id', $this->id)->count(),
            'report assignment record' => ReportAssignment::where('truck_id', $this->id)->count(),
        ];

        $nonZero = [];
        foreach ($counts as $name => $count) {
            if ($count > 0) {
                $nonZero[$name] = $count;
            }
        }

        return $nonZero;
    }

    /** Extracts the numeric part of a truck code (e.g., "TRUCK-001" -> 1). */
    public static function codeNumber(string $code): int
    {
        $digits = '';
        for ($i = 0; $i < strlen($code); $i++) {
            if (ctype_digit($code[$i])) {
                $digits = $digits.$code[$i];
            }
        }

        return (int) $digits;
    }

    /** TRUCK-001 becomes "Truck #01" (the label used in the design). */
    public function getLabelAttribute()
    {
        $number = self::codeNumber($this->truck_code);

        return 'Truck #'.str_pad((string) $number, 2, '0', STR_PAD_LEFT);
    }

    /** CSS class of the status badge, for example badge-OnRoute. */
    public function getBadgeClassAttribute()
    {
        return 'badge-'.str_replace(' ', '', $this->status);
    }

    public function getSelectLabelAttribute()
    {
        if ($this->collector) {
            return $this->label.' — '.$this->collector->name;
        }

        return $this->label;
    }

    /** Main driver's status (Present or Absent) for the given date. */
    public function driverStatusForDate(?string $date = null): string
    {
        $workDate = $date;
        if (! $workDate) {
            $workDate = now()->toDateString();
        }
        if (
            $this->driver_status_date
            && $this->driver_status_date->toDateString() === $workDate
            && $this->driver_status === 'Absent'
        ) {
            return 'Absent';
        }

        return 'Present';
    }

    /** Summarizes today's crew (driver + present regular + covering helpers). */
    public function todayCrewSummary(?string $date = null): array
    {
        $workDate = $date;
        if (! $workDate) {
            $workDate = now()->toDateString();
        }

        if ($this->relationLoaded('crewMembers')) {
            $homeHelpers = $this->crewMembers;
        } else {
            $homeHelpers = $this->crewMembers()->get();
        }

        $homeIds = $homeHelpers->pluck('id')->all();
        $homeDeployments = [];
        if (count($homeIds) > 0) {
            $rows = CrewDailyDeployment::with('assignedTruck')
                ->whereDate('work_date', $workDate)
                ->whereIn('truck_crew_member_id', $homeIds)
                ->get();
            foreach ($rows as $row) {
                $homeDeployments[$row->truck_crew_member_id] = $row;
            }
        }

        $presentHelpers = [];
        $absentHelpers = [];
        $movedOutHelpers = [];

        foreach ($homeHelpers as $member) {
            $deployment = null;
            if (isset($homeDeployments[$member->id])) {
                $deployment = $homeDeployments[$member->id];
            }
            $todayStatus = $member->todayStatus($deployment);
            $todayTruckId = $member->todayTruckId($deployment);

            if ($todayStatus === 'Absent') {
                $absentHelpers[] = $member->name;
            } elseif ($todayTruckId && $todayTruckId !== (int) $this->id) {
                $targetLabel = 'another truck';
                if ($deployment && $deployment->assignedTruck) {
                    $targetLabel = $deployment->assignedTruck->label;
                }
                $movedOutHelpers[] = [
                    'name' => $member->name,
                    'to_truck' => $targetLabel,
                ];
            } else {
                $presentHelpers[] = [
                    'name' => $member->name,
                    'is_covering' => false,
                    'from_truck' => null,
                ];
            }
        }

        $incomingRows = CrewDailyDeployment::with('crewMember.homeTruck')
            ->whereDate('work_date', $workDate)
            ->where('status', 'Present')
            ->where('assigned_truck_id', $this->id)
            ->get();

        foreach ($incomingRows as $incoming) {
            $helper = $incoming->crewMember;
            if (! $helper || ! $helper->is_active || (int) $helper->truck_id === (int) $this->id) {
                continue;
            }
            $fromLabel = 'another truck';
            if ($helper->homeTruck) {
                $fromLabel = $helper->homeTruck->label;
            }
            $presentHelpers[] = [
                'name' => $helper->name,
                'is_covering' => true,
                'from_truck' => $fromLabel,
            ];
        }

        $regularDriverCount = 0;
        $driverStatus = 'Absent';
        $driverName = null;
        if ($this->collector) {
            $regularDriverCount = 1;
            $driverStatus = $this->driverStatusForDate($workDate);
            $driverName = $this->collector->name;
        }
        $backupDriverName = null;
        if ($this->backupCollector) {
            $backupDriverName = $this->backupCollector->name;
        }
        $backupActive = $driverStatus === 'Absent' && $this->backupCollector !== null;
        $needsDriver = $this->status !== 'Maintenance'
            && (! $this->collector || ($driverStatus === 'Absent' && ! $this->backupCollector));

        $driverPresentCount = 0;
        if (($this->collector && $driverStatus === 'Present') || $backupActive) {
            $driverPresentCount = 1;
        }

        $presentCount = $driverPresentCount + count($presentHelpers);
        $regularCount = $regularDriverCount + $homeHelpers->count();

        return [
            'driver_name' => $driverName,
            'driver_status' => $driverStatus,
            'backup_driver_name' => $backupDriverName,
            'backup_active' => $backupActive,
            'needs_driver' => $needsDriver,
            'present_helpers' => $presentHelpers,
            'absent_helpers' => $absentHelpers,
            'moved_out_helpers' => $movedOutHelpers,
            'present_count' => $presentCount,
            'regular_count' => $regularCount,
            'needs_cover' => $this->status !== 'Maintenance' && $presentCount < 4,
        ];
    }
}

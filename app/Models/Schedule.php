<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Schedule extends Model
{
    public const DAYS = [
        'Mon' => 'Monday',
        'Tue' => 'Tuesday',
        'Wed' => 'Wednesday',
        'Thu' => 'Thursday',
        'Fri' => 'Friday',
        'Sat' => 'Saturday',
        'Sun' => 'Sunday',
    ];

    protected $fillable = [
        'truck_id',
        'barangay_id',
        'truck_route_id',
        'days',
        'pickup_time',
        'time_range',
        'is_active',
    ];

    protected $casts = ['days' => 'array', 'is_active' => 'boolean'];

    public function truck()
    {
        return $this->belongsTo(Truck::class);
    }

    public function barangay()
    {
        return $this->belongsTo(Barangay::class);
    }

    public function route()
    {
        return $this->belongsTo(TruckRoute::class, 'truck_route_id');
    }

    /** Schedules with intact truck, barangay, and route links. */
    public function scopeUsable(Builder $query)
    {
        return $query->whereHas('truck')->whereHas('barangay')->where(function ($inner) {
            $inner->whereDoesntHave('route')->orWhereHas('route', function ($routeQuery) {
                $routeQuery->whereHas('truck')->whereHas('barangay');
            });
        });
    }

    public function getTruckLabelAttribute()
    {
        if ($this->truck) {
            return $this->truck->label;
        }

        return 'No truck assigned';
    }

    public function getTruckColorAttribute()
    {
        if ($this->truck) {
            return $this->truck->color;
        }

        return '#868E96';
    }

    public function getBarangayNameAttribute()
    {
        if ($this->barangay) {
            return $this->barangay->name;
        }

        return 'No barangay';
    }

    /** True when the CGSO must choose a truck or barangay for this schedule again. */
    public function getNeedsReassignmentAttribute()
    {
        return $this->truck === null || $this->barangay === null;
    }

    public function runsToday()
    {
        $today = now()->format('D');
        $days = $this->days;
        if (! $days) {
            $days = [];
        }

        return in_array($today, $days);
    }

    /** True when the assigned truck is under maintenance. */
    public function getServiceInterruptedAttribute()
    {
        return $this->truck && $this->truck->status === 'Maintenance';
    }

    public function getStatusLabelAttribute()
    {
        if ($this->service_interrupted) {
            return 'Service interrupted';
        }

        return 'Active';
    }

    public function getStatusBadgeClassAttribute()
    {
        if ($this->service_interrupted) {
            return 'badge-Maintenance';
        }

        return 'badge-Active';
    }

    /** True for old schedules that still have no exact pickup time. */
    public function getNeedsPickupTimeAttribute()
    {
        return empty($this->pickup_time);
    }

    /** "07:00:00" becomes "7:00 AM". */
    public function getPickupTimeLabelAttribute()
    {
        if (empty($this->pickup_time)) {
            return 'Time to be set';
        }

        return date('g:i A', strtotime($this->pickup_time));
    }

    /** Keeps day keys in Monday-to-Sunday order. */
    public static function orderDays(array $days): array
    {
        $ordered = [];
        foreach (array_keys(self::DAYS) as $key) {
            if (in_array($key, $days)) {
                $ordered[] = $key;
            }
        }

        return $ordered;
    }

    /** "Monday, Wednesday, Friday" / "Monday - Saturday" / "Everyday" */
    public function getDaysLabelAttribute()
    {
        $allKeys = array_keys(self::DAYS);
        $savedDays = $this->days;
        if (! $savedDays) {
            $savedDays = [];
        }

        $selected = self::orderDays($savedDays);
        $positions = [];
        foreach ($selected as $key) {
            $positions[] = array_search($key, $allKeys, true);
        }

        if (count($selected) === 7) {
            return 'Everyday';
        }
        if (count($selected) === 0) {
            return '—';
        }

        $firstPosition = $positions[0];
        $lastPosition = $positions[count($positions) - 1];
        $isOneBlock = ($lastPosition - $firstPosition) === (count($positions) - 1);
        if ($isOneBlock && count($selected) >= 3) {
            return self::DAYS[$selected[0]].' - '.self::DAYS[$selected[count($selected) - 1]];
        }

        $names = [];
        foreach ($selected as $key) {
            $names[] = self::DAYS[$key];
        }

        return implode(', ', $names);
    }

    /** Finds another active schedule on the same truck, time, and day. */
    public static function findConflict(
        int|string|null $truckId,
        ?string $pickupTime,
        mixed $days,
        int|string|null $ignoreId = null
    ) {
        if (! $truckId || ! $pickupTime || ! is_array($days) || count($days) === 0) {
            return null;
        }

        $others = self::where('truck_id', $truckId)
            ->where('is_active', true)
            ->whereNotNull('pickup_time')
            ->get();
        foreach ($others as $other) {
            if ($ignoreId && $other->id == $ignoreId) {
                continue;
            }
            if (date('H:i', strtotime($other->pickup_time)) !== date('H:i', strtotime($pickupTime))) {
                continue;
            }
            $otherDays = $other->days;
            if (! is_array($otherDays)) {
                $otherDays = [];
            }
            foreach ($days as $day) {
                if (in_array($day, $otherDays)) {
                    return $other;
                }
            }
        }

        return null;
    }
}

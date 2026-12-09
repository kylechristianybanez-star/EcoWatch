<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TruckCrewMember extends Model
{
    protected $fillable = ['truck_id', 'name', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function homeTruck()
    {
        return $this->belongsTo(Truck::class, 'truck_id');
    }

    public function deployments()
    {
        return $this->hasMany(CrewDailyDeployment::class, 'truck_crew_member_id');
    }

    public function deploymentForDate(string $date)
    {
        return $this->deployments()->whereDate('work_date', $date)->first();
    }

    /** Returns Present (default) or Absent for the given deployment row. */
    public function todayStatus(?CrewDailyDeployment $deployment = null): string
    {
        if ($deployment && $deployment->status === 'Absent') {
            return 'Absent';
        }

        return 'Present';
    }

    /** Returns which truck this collector rides today, or null when Absent. */
    public function todayTruckId(?CrewDailyDeployment $deployment = null): ?int
    {
        if ($this->todayStatus($deployment) === 'Absent') {
            return null;
        }
        if ($deployment && $deployment->assigned_truck_id) {
            return (int) $deployment->assigned_truck_id;
        }

        return (int) $this->truck_id;
    }
}

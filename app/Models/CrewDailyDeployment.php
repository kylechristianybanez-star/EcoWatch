<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Daily attendance and temporary truck cover-up override for a crew helper. */
class CrewDailyDeployment extends Model
{
    public const STATUSES = ['Present', 'Absent'];

    protected $fillable = [
        'truck_crew_member_id',
        'work_date',
        'status',
        'assigned_truck_id',
        'note',
    ];

    protected $casts = ['work_date' => 'date'];

    public function crewMember()
    {
        return $this->belongsTo(TruckCrewMember::class, 'truck_crew_member_id');
    }

    public function assignedTruck()
    {
        return $this->belongsTo(Truck::class, 'assigned_truck_id');
    }
}

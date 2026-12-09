<?php

namespace App\Models;

use App\Support\FormInput;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TruckRoute extends Model
{
    protected $fillable = ['truck_id', 'barangay_id', 'name', 'path'];

    protected $casts = ['path' => 'array'];

    public function truck()
    {
        return $this->belongsTo(Truck::class);
    }

    public function barangay()
    {
        return $this->belongsTo(Barangay::class);
    }

    public function areas()
    {
        return $this->hasMany(CollectionArea::class)->orderBy('sort');
    }

    public function schedules()
    {
        return $this->hasMany(Schedule::class);
    }

    /** Routes with intact truck and barangay links. */
    public function scopeUsable(Builder $query)
    {
        return $query->whereHas('truck')->whereHas('barangay');
    }

    /** Routes that need the CGSO to choose a truck or barangay again. */
    public function scopeNeedingReassignment(Builder $query)
    {
        return $query->where(function ($inner) {
            $inner->whereDoesntHave('truck')->orWhereDoesntHave('barangay');
        });
    }

    public function getIsUsableAttribute()
    {
        return $this->truck !== null && $this->barangay !== null;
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

    /** Short text that tells the CGSO what to do, or null when the route is fine. */
    public function getProblemAttribute()
    {
        if (! $this->truck && ! $this->barangay) {
            return 'This route has no truck and no barangay. Open it and choose both.';
        }
        if (! $this->truck) {
            return 'The truck of this route was removed. Open it and choose a replacement truck.';
        }
        if (! $this->barangay) {
            return 'The barangay of this route was removed. Open it and choose a barangay.';
        }

        return null;
    }

    /** Formats route data for Leaflet maps with safe fallbacks. */
    public function toMap()
    {
        $path = $this->path;
        if (! is_array($path)) {
            $path = [];
        }
        // Filter to valid [lat, lng] pairs so corrupt paths cannot break maps.
        $cleanPath = FormInput::path(json_encode($path));

        return [
            'id' => $this->id,
            'name' => $this->name,
            'truck' => $this->truck_label,
            'truck_id' => $this->truck_id,
            'color' => $this->truck_color,
            'barangay' => $this->barangay_name,
            'barangay_id' => $this->barangay_id,
            'path' => $cleanPath,
        ];
    }

    /** Converts usable routes into plain arrays for the Leaflet map. */
    public static function toMapList(iterable $routes): array
    {
        $mapRoutes = [];
        foreach ($routes as $route) {
            if ($route->is_usable) {
                $mapRoutes[] = $route->toMap();
            }
        }

        return $mapRoutes;
    }
}

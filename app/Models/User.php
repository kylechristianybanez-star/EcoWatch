<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    public const ROLES = [
        'cgso' => 'CGSO',
        'resident' => 'Resident',
        'official' => 'Barangay Official',
        'collector' => 'Collector',
    ];

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'barangay_id',
        'phone',
        'is_active',
        'must_change_password',
        'deactivated_at',
    ];

    // Default values for a new account (the database has the same defaults).
    protected $attributes = ['is_active' => true, 'must_change_password' => false];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_active' => 'boolean',
        'must_change_password' => 'boolean',
        'deactivated_at' => 'datetime',
    ];

    public function barangay()
    {
        return $this->belongsTo(Barangay::class);
    }

    public function truck()
    {
        return $this->hasOne(Truck::class, 'collector_id');
    }

    public function backupTruck()
    {
        return $this->hasOne(Truck::class, 'backup_collector_id');
    }

    /** Collector's main truck, or backup truck when assigned as backup. */
    public function assignedTruck(): ?Truck
    {
        if ($this->truck) {
            return $this->truck;
        }

        return $this->backupTruck;
    }

    /** True if collector owns the report or is backup for its truck/driver. */
    public function canHandleReport(Report $report): bool
    {
        if ((int) $report->collector_id === (int) $this->id) {
            return true;
        }

        $backupTruck = $this->backupTruck;
        if (! $backupTruck) {
            return false;
        }

        $isBackupTruck = $report->assigned_truck_id !== null
            && (int) $report->assigned_truck_id === (int) $backupTruck->id;
        if ($isBackupTruck) {
            return true;
        }

        $isBackupDriver = $backupTruck->collector_id !== null
            && (int) $report->collector_id === (int) $backupTruck->collector_id;
        if ($isBackupDriver) {
            return true;
        }

        return false;
    }

    public function isRole(string ...$roles)
    {
        return in_array($this->role, $roles, true);
    }

    public function roleLabel()
    {
        if (array_key_exists($this->role, self::ROLES)) {
            return self::ROLES[$this->role];
        }

        return ucfirst($this->role);
    }

    /** Where each role lands after login. */
    public function homeRoute()
    {
        if ($this->role === 'cgso') {
            return route('cgso.dashboard');
        }
        if ($this->role === 'official') {
            return route('official.dashboard');
        }
        if ($this->role === 'collector') {
            return route('collector.dashboard');
        }

        return route('resident.dashboard');
    }

    /** True if user owns history records (deactivate instead of deleting). */
    public function hasImportantRecords()
    {
        if (Report::where('user_id', $this->id)->exists()) {
            return true;
        }
        if (Report::where('collector_id', $this->id)->orWhere('verified_by', $this->id)->exists()) {
            return true;
        }
        if (CollectionNote::where('user_id', $this->id)->exists()) {
            return true;
        }
        $hasAssignments = ReportAssignment::where('collector_id', $this->id)
            ->orWhere('assigned_by', $this->id)
            ->exists();
        if ($hasAssignments) {
            return true;
        }
        if (ReportReview::where('user_id', $this->id)->exists()) {
            return true;
        }

        return false;
    }

    /** Reports of this collector that are not finished yet. */
    public function openReportCount()
    {
        $openStatuses = ['Assigned', 'In Progress', 'For Verification', 'Reopened'];

        return Report::where('collector_id', $this->id)->whereIn('status', $openStatuses)->count();
    }

    /** Count of actionable reports/feedback shown as an alert badge in navigation. */
    public function pendingAttentionCount(): int
    {
        if ($this->role === 'cgso') {
            $openReviews = Report::whereIn('status', ['Pending', 'For Verification'])->count();

            return $openReviews + Report::needsFeedbackReview()->count();
        }

        if ($this->role === 'collector') {
            $truck = $this->assignedTruck();
            $isBackup = $truck !== null && (int) $truck->backup_collector_id === (int) $this->id;
            $userId = $this->id;

            return Report::whereIn('status', ['Assigned', 'Reopened'])
                ->where(function ($query) use ($userId, $truck, $isBackup) {
                    $query->where('collector_id', $userId);
                    if ($isBackup && $truck) {
                        $query->orWhere('assigned_truck_id', $truck->id);
                        if ($truck->collector_id) {
                            $query->orWhere('collector_id', $truck->collector_id);
                        }
                    }
                })
                ->count();
        }

        return Report::where('user_id', $this->id)
            ->whereIn('status', ['For Verification', 'Resolved', 'Not Resolved'])
            ->count();
    }
}

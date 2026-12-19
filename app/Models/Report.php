<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Report extends Model
{
    public const CATEGORIES = [
        'Overflowing Garbage',
        'Illegal Dumping',
        'Missed Collection',
        'Uncollected Garbage',
        'Missing Bin / Sack',
    ];

    public const STATUSES = [
        'Pending',
        'Assigned',
        'In Progress',
        'For Verification',
        'Resolved',
        'Reopened',
        'Closed',
        'Not Resolved',
    ];

    public const ACTIVE_COLLECTOR_STATUSES = [
        'Assigned',
        'In Progress',
        'For Verification',
        'Reopened',
    ];

    // Allowed status changes: current status => statuses it can move to.
    public const NEXT_STATUSES = [
        'Pending' => ['Assigned'],
        'Assigned' => ['In Progress'],
        'In Progress' => ['For Verification'],
        'For Verification' => ['Resolved', 'Reopened'],
        'Reopened' => ['In Progress'],
        // CGSO can reopen it, or the resident confirms and it is Closed.
        'Resolved' => ['Reopened', 'Closed', 'Not Resolved'],
        'Not Resolved' => ['Reopened', 'Resolved', 'Closed'],
        'Closed' => [], // final status
    ];

    protected $fillable = [
        'code',
        'category',
        'barangay_id',
        'user_id',
        'location_text',
        'description',
        'lat',
        'lng',
        'photo_path',
        'before_photo',
        'after_photo',
        'status',
        'assigned_truck_id',
        'collector_id',
        'target_date',
        'instructions',
        'assigned_at',
        'started_at',
        'submitted_at',
        'verified_at',
        'verified_by',
        'collector_remarks',
        'rejection_reason',
        'rejected_at',
        'resident_feedback',
        'feedback_rating',
        'feedback_comment',
        'feedback_at',
        'submission_token',
        'feedback_review_id',
        'feedback_reviewed_at',
        'feedback_followup_note',
    ];

    protected $casts = [
        'target_date' => 'date',
        'assigned_at' => 'datetime',
        'started_at' => 'datetime',
        'submitted_at' => 'datetime',
        'verified_at' => 'datetime',
        'rejected_at' => 'datetime',
        'feedback_at' => 'datetime',
        'feedback_rating' => 'integer',
        'feedback_reviewed_at' => 'datetime',
    ];

    public function barangay()
    {
        return $this->belongsTo(Barangay::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function truck()
    {
        return $this->belongsTo(Truck::class, 'assigned_truck_id');
    }

    public function collector()
    {
        return $this->belongsTo(User::class, 'collector_id');
    }

    public function verifier()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function logs()
    {
        return $this->hasMany(ReportLog::class)->orderBy('id');
    }

    public function assignments()
    {
        return $this->hasMany(ReportAssignment::class)->orderBy('id');
    }

    public function reviews()
    {
        return $this->hasMany(ReportReview::class)->orderBy('id');
    }

    /** The newest cleanup submission of this report (collector evidence). */
    public function latestSubmission()
    {
        // Latest "Submitted" review row (constraint must stay inside ofMany).
        return $this->hasOne(ReportReview::class)->ofMany(['id' => 'max'], function ($query) {
            $query->where('action', 'Submitted');
        });
    }

    /** The newest CGSO approval review of this report (including optional remarks). */
    public function latestApproval()
    {
        return $this->hasOne(ReportReview::class)->ofMany(['id' => 'max'], function ($query) {
            $query->where('action', 'Approved');
        });
    }

    /** Unreviewed "Not Resolved" feedback for the newest cleanup submission. */
    public function scopeNeedsFeedbackReview(Builder $query)
    {
        $latestSubquery = 'select max(id) from report_reviews '
            ."where report_reviews.report_id = reports.id and report_reviews.action = 'Submitted'";
        $existsSubquery = 'select 1 from report_reviews '
            ."where report_reviews.report_id = reports.id and report_reviews.action = 'Submitted'";

        return $query->where('resident_feedback', 'Not Resolved')
            ->whereNull('feedback_reviewed_at')
            ->where(function ($inner) use ($latestSubquery, $existsSubquery) {
                $inner->whereRaw("feedback_review_id = ({$latestSubquery})")
                    ->orWhere(function ($old) use ($existsSubquery) {
                        $old->whereNull('feedback_review_id')
                            ->whereRaw("not exists ({$existsSubquery})");
                    });
            });
    }

    /** Returns feedback only if it applies to the latest cleanup attempt. */
    public function getCurrentFeedbackAttribute()
    {
        if (! $this->resident_feedback) {
            return null;
        }
        $latest = $this->latestSubmission;
        // Older reports have no saved cleanup submission. Their feedback counts as current.
        if (! $latest && ! $this->feedback_review_id) {
            return $this->resident_feedback;
        }
        if (! $this->feedback_review_id) {
            return null;
        }
        if (! $latest || (int) $latest->id !== (int) $this->feedback_review_id) {
            return null;
        }

        return $this->resident_feedback;
    }

    /** Returns the rating only when feedback applies to the latest cleanup attempt. */
    public function getCurrentRatingAttribute(): ?int
    {
        if ($this->current_feedback === null || ! $this->feedback_rating) {
            return null;
        }

        return (int) $this->feedback_rating;
    }

    /** Returns the comment only when feedback applies to the latest cleanup attempt. */
    public function getCurrentCommentAttribute(): ?string
    {
        if ($this->current_feedback === null || ! $this->feedback_comment) {
            return null;
        }

        return $this->feedback_comment;
    }

    /** True when CGSO can assign a collector (not while In Progress with one). */
    public function canBeAssigned()
    {
        if (in_array($this->status, ['Pending', 'Assigned', 'Reopened'])) {
            return true;
        }

        $activeWithoutCollector = $this->status === 'In Progress' || $this->status === 'For Verification';

        return $activeWithoutCollector && $this->collector_id === null;
    }

    /** Older reports that are in progress but have no responsible collector yet. */
    public function scopeNeedsCollector(Builder $query)
    {
        return $query->whereNull('collector_id')
            ->whereIn('status', self::ACTIVE_COLLECTOR_STATUSES);
    }

    /** True for older reports that are in progress but have no responsible collector. */
    public function getNeedsCollectorAttribute()
    {
        return $this->collector_id === null
            && in_array($this->status, self::ACTIVE_COLLECTOR_STATUSES);
    }

    /** CSS class of the status badge, for example badge-ForVerification. */
    public function getBadgeClassAttribute()
    {
        return 'badge-'.str_replace(' ', '', $this->status);
    }

    /** True when the report may move from its current status to $newStatus. */
    public function canChangeTo(string $newStatus)
    {
        if (! array_key_exists($this->status, self::NEXT_STATUSES)) {
            return false;
        }

        return in_array($newStatus, self::NEXT_STATUSES[$this->status]);
    }

    public function addLog(string $status, string $message)
    {
        $this->logs()->create([
            'status' => $status,
            'message' => $message,
            'logged_on' => now()->toDateString(),
        ]);
    }

    /** Formats a 1-5 feedback rating as star characters, or empty string. */
    public function starsText(?int $rating = null): string
    {
        $value = $rating;
        if ($value === null) {
            $value = $this->current_rating;
        }
        if (! $value || $value < 1 || $value > 5) {
            return '';
        }

        return str_repeat('★', $value).str_repeat('☆', 5 - $value);
    }
}

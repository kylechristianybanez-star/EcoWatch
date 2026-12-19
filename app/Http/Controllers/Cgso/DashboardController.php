<?php

namespace App\Http\Controllers\Cgso;

use App\Http\Controllers\Controller;
use App\Models\Barangay;
use App\Models\Report;
use App\Models\Schedule;
use App\Models\Truck;
use App\Models\TruckRoute;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Summary stats, detailed custom reports, and charts for the CGSO dashboard. */
class DashboardController extends Controller
{
    /** Parses a YYYY-MM-DD query string safely, returning $fallback when invalid. */
    private function parseDateInput(mixed $rawValue, Carbon $fallback): Carbon
    {
        if (! is_string($rawValue) || $rawValue === '') {
            return $fallback->copy();
        }

        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $rawValue);
            if ($parsed && $parsed->format('Y-m-d') === $rawValue) {
                return $parsed;
            }
        } catch (\Exception $error) {
            return $fallback->copy();
        }

        return $fallback->copy();
    }

    /** Resolves Daily, Weekly, Monthly, Yearly, Custom (From-To), or All-Time range. */
    private function resolvePeriodRange(Request $request): array
    {
        $allowedPeriods = ['daily', 'weekly', 'monthly', 'yearly', 'custom'];
        $period = $request->query('period');
        if (! in_array($period, $allowedPeriods, true)) {
            $period = 'all';
        }

        $now = now();
        $weekDate = $now->toDateString();
        $monthValue = $now->format('Y-m');
        $yearValue = $now->format('Y');
        $defaultFrom = $now->copy()->subDays(6);
        $dateFrom = $defaultFrom->toDateString();
        $dateTo = $now->toDateString();

        if ($period === 'daily') {
            $start = $now->copy()->startOfDay();
            $end = $now->copy()->endOfDay();

            return [
                'period' => 'daily',
                'label' => 'Today ('.$now->format('M j, Y').')',
                'start' => $start,
                'end' => $end,
                'weekDate' => $weekDate,
                'monthValue' => $monthValue,
                'yearValue' => $yearValue,
                'dateFrom' => $dateTo,
                'dateTo' => $dateTo,
            ];
        }

        if ($period === 'weekly') {
            $ref = $this->parseDateInput($request->query('week_date'), $now);
            $start = $ref->copy()->startOfWeek();
            $end = $ref->copy()->endOfWeek();

            return [
                'period' => 'weekly',
                'label' => 'Weekly Report ('.$start->format('M j').' - '.$end->format('M j, Y').')',
                'start' => $start,
                'end' => $end,
                'weekDate' => $ref->toDateString(),
                'monthValue' => $monthValue,
                'yearValue' => $yearValue,
                'dateFrom' => $dateFrom,
                'dateTo' => $dateTo,
            ];
        }

        if ($period === 'monthly') {
            $rawMonth = $request->query('month');
            $ref = $now->copy();
            if (is_string($rawMonth) && $rawMonth !== '') {
                try {
                    $parsedMonth = Carbon::createFromFormat('Y-m', $rawMonth);
                    if ($parsedMonth) {
                        $ref = $parsedMonth;
                    }
                } catch (\Exception $error) {
                    $ref = $now->copy();
                }
            }
            $start = $ref->copy()->startOfMonth();
            $end = $ref->copy()->endOfMonth();

            return [
                'period' => 'monthly',
                'label' => 'Monthly Report ('.$ref->format('F Y').')',
                'start' => $start,
                'end' => $end,
                'weekDate' => $weekDate,
                'monthValue' => $ref->format('Y-m'),
                'yearValue' => $yearValue,
                'dateFrom' => $dateFrom,
                'dateTo' => $dateTo,
            ];
        }

        if ($period === 'yearly') {
            $rawYear = $request->query('year');
            $yearInt = (int) $now->year;
            if (is_scalar($rawYear) && (int) $rawYear >= 2020 && (int) $rawYear <= 2100) {
                $yearInt = (int) $rawYear;
            }
            $ref = Carbon::create($yearInt, 1, 1);
            $start = $ref->copy()->startOfYear();
            $end = $ref->copy()->endOfYear();

            return [
                'period' => 'yearly',
                'label' => 'Yearly Report ('.$yearInt.')',
                'start' => $start,
                'end' => $end,
                'weekDate' => $weekDate,
                'monthValue' => $monthValue,
                'yearValue' => (string) $yearInt,
                'dateFrom' => $dateFrom,
                'dateTo' => $dateTo,
            ];
        }

        if ($period === 'custom') {
            $fromDate = $this->parseDateInput($request->query('date_from'), $defaultFrom);
            $toDate = $this->parseDateInput($request->query('date_to'), $now);
            if ($fromDate->gt($toDate)) {
                $swap = $fromDate;
                $fromDate = $toDate;
                $toDate = $swap;
            }
            $start = $fromDate->copy()->startOfDay();
            $end = $toDate->copy()->endOfDay();

            return [
                'period' => 'custom',
                'label' => 'Detailed Report ('.$fromDate->format('M j, Y').' - '.$toDate->format('M j, Y').')',
                'start' => $start,
                'end' => $end,
                'weekDate' => $weekDate,
                'monthValue' => $monthValue,
                'yearValue' => $yearValue,
                'dateFrom' => $fromDate->toDateString(),
                'dateTo' => $toDate->toDateString(),
            ];
        }

        return [
            'period' => 'all',
            'label' => 'All-Time Summary',
            'start' => null,
            'end' => null,
            'weekDate' => $weekDate,
            'monthValue' => $monthValue,
            'yearValue' => $yearValue,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
        ];
    }

    /** Reads optional Barangay and Status report filters from query parameters. */
    private function resolveExtraFilters(Request $request): array
    {
        $barangayId = null;
        $rawBarangay = $request->query('barangay_id');
        if (is_scalar($rawBarangay) && (int) $rawBarangay > 0) {
            $barangayId = (int) $rawBarangay;
        }

        $statusFilter = '';
        $rawStatus = $request->query('status');
        if (is_string($rawStatus) && in_array($rawStatus, Report::STATUSES, true)) {
            $statusFilter = $rawStatus;
        }

        return [
            'barangayId' => $barangayId,
            'status' => $statusFilter,
        ];
    }

    /** Applies date range, barangay, and status filters to any Report query. */
    private function applyReportFilters(
        Builder $query,
        ?Carbon $start,
        ?Carbon $end,
        ?int $barangayId,
        string $statusFilter,
        string $tablePrefix = ''
    ): void {
        if ($start && $end) {
            $query->whereBetween($tablePrefix.'created_at', [$start, $end]);
        }
        if ($barangayId !== null) {
            $query->where($tablePrefix.'barangay_id', $barangayId);
        }
        if ($statusFilter !== '') {
            $query->where($tablePrefix.'status', $statusFilter);
        }
    }

    /** Groups reports by date so CGSO can review daily resolution counts in a range. */
    private function buildDailyBreakdown(Collection $allRows): array
    {
        $daily = [];
        foreach ($allRows as $row) {
            $dayKey = $row->created_at->format('Y-m-d');
            if (! isset($daily[$dayKey])) {
                $daily[$dayKey] = [
                    'date_label' => $row->created_at->format('M j, Y'),
                    'total' => 0,
                    'pending' => 0,
                    'ongoing' => 0,
                    'resolved_closed' => 0,
                    'not_resolved' => 0,
                ];
            }
            $daily[$dayKey]['total']++;
            if ($row->status === 'Pending') {
                $daily[$dayKey]['pending']++;
            } elseif (in_array($row->status, ['Assigned', 'In Progress', 'For Verification', 'Reopened'], true)) {
                $daily[$dayKey]['ongoing']++;
            } elseif (in_array($row->status, ['Resolved', 'Closed'], true)) {
                $daily[$dayKey]['resolved_closed']++;
            } elseif ($row->status === 'Not Resolved') {
                $daily[$dayKey]['not_resolved']++;
            }
        }

        krsort($daily);

        return array_values($daily);
    }

    /** Builds period summary counts, per-status breakdown, daily table, charts, and rows. */
    private function buildPeriodSummary(
        ?Carbon $start,
        ?Carbon $end,
        ?int $barangayId = null,
        string $statusFilter = ''
    ): array {
        $baseQuery = Report::with(['barangay', 'user', 'collector', 'truck', 'latestSubmission'])->latest('id');
        $this->applyReportFilters($baseQuery, $start, $end, $barangayId, $statusFilter);
        $allMatching = $baseQuery->get();

        $total = $allMatching->count();
        $resolved = 0;
        $inProgress = 0;
        $pending = 0;
        $ratingSum = 0;
        $ratedCount = 0;

        $statusCounts = [];
        foreach (Report::STATUSES as $statusName) {
            $statusCounts[$statusName] = 0;
        }

        foreach ($allMatching as $report) {
            if (isset($statusCounts[$report->status])) {
                $statusCounts[$report->status]++;
            }
            if ($report->status === 'Resolved' || $report->status === 'Closed') {
                $resolved++;
            } elseif (in_array($report->status, ['Assigned', 'In Progress', 'For Verification', 'Reopened'], true)) {
                $inProgress++;
            } elseif ($report->status === 'Pending' || $report->status === 'Not Resolved') {
                $pending++;
            }
            $currentRating = $report->current_rating;
            if ($currentRating) {
                $ratingSum += $currentRating;
                $ratedCount++;
            }
        }

        $rate = 0;
        if ($total > 0) {
            $rate = round($resolved / $total * 100);
        }

        $avgRating = null;
        if ($ratedCount > 0) {
            $avgRating = round($ratingSum / $ratedCount, 1);
        }

        $byCategoryQuery = Report::selectRaw('category, count(*) as total')->groupBy('category');
        $this->applyReportFilters($byCategoryQuery, $start, $end, $barangayId, $statusFilter);
        $byCategory = $byCategoryQuery->pluck('total', 'category');

        $byBarangayQuery = Report::join('barangays', 'barangays.id', '=', 'reports.barangay_id')
            ->selectRaw('barangays.name as name, count(*) as total')
            ->groupBy('barangays.name');
        $this->applyReportFilters($byBarangayQuery, $start, $end, $barangayId, $statusFilter, 'reports.');
        $byBarangay = $byBarangayQuery->pluck('total', 'name');

        return [
            'summary' => [
                'total' => $total,
                'resolved' => $resolved,
                'in_progress' => $inProgress,
                'pending' => $pending,
                'resolution_rate' => $rate,
                'avg_rating' => $avgRating,
                'rated_count' => $ratedCount,
            ],
            'statusCounts' => $statusCounts,
            'dailyBreakdown' => $this->buildDailyBreakdown($allMatching),
            'byCategory' => $byCategory,
            'byBarangay' => $byBarangay,
            'rows' => $allMatching->take(100),
        ];
    }

    /** Counts today's schedules with all areas marked Done. */
    private function countCompletedSchedules(array $todaySchedules): int
    {
        $completed = 0;
        foreach ($todaySchedules as $schedule) {
            if (! $schedule->route || $schedule->route->areas->isEmpty()) {
                continue;
            }
            $allDone = true;
            foreach ($schedule->route->areas as $area) {
                if ($area->today_status !== 'Done') {
                    $allDone = false;
                }
            }
            if ($allDone) {
                $completed++;
            }
        }

        return $completed;
    }

    public function index(Request $request)
    {
        // Filter active schedules running today.
        $todaySchedules = [];
        $activeSchedules = Schedule::usable()->with('route.areas')->where('is_active', true)->get();
        foreach ($activeSchedules as $schedule) {
            if ($schedule->runsToday()) {
                $todaySchedules[] = $schedule;
            }
        }

        $completed = $this->countCompletedSchedules($todaySchedules);

        $periodInfo = $this->resolvePeriodRange($request);
        $extraFilters = $this->resolveExtraFilters($request);
        $periodData = $this->buildPeriodSummary(
            $periodInfo['start'],
            $periodInfo['end'],
            $extraFilters['barangayId'],
            $extraFilters['status']
        );

        $activeRoutes = TruckRoute::usable()->whereHas('schedules', function ($query) {
            $query->where('is_active', true);
        })->count();

        $stats = [
            'Total Residents' => User::where('role', 'resident')->count(),
            'Total Collectors' => User::where('role', 'collector')->count(),
            'Total Trucks' => Truck::count(),
            'Active Routes' => $activeRoutes,
            "Today's Collections" => count($todaySchedules),
            'Completed Collections' => $completed,
            'Unresolved Reports' => Report::whereNotIn('status', ['Resolved', 'Closed'])->count(),
            'Resolved Reports' => Report::whereIn('status', ['Resolved', 'Closed'])->count(),
        ];

        // Things the CGSO still has to do.
        $needsCollectorCount = Report::needsCollector()->count();
        $waitingVerificationCount = Report::where('status', 'For Verification')->count();
        $pendingCount = Report::where('status', 'Pending')->count();
        $feedbackCount = Report::needsFeedbackReview()->count();
        $todoCounts = [
            'pending' => $pendingCount,
            'verification' => $waitingVerificationCount,
            'needsCollector' => $needsCollectorCount,
            'feedback' => $feedbackCount,
        ];

        return view('cgso.dashboard', [
            'stats' => $stats,
            'periodInfo' => $periodInfo,
            'reportSummary' => $periodData['summary'],
            'statusCounts' => $periodData['statusCounts'],
            'dailyBreakdown' => $periodData['dailyBreakdown'],
            'summaryRows' => $periodData['rows'],
            'byCategory' => $periodData['byCategory'],
            'byBarangay' => $periodData['byBarangay'],
            'barangays' => Barangay::orderBy('name')->get(),
            'selectedBarangayId' => $extraFilters['barangayId'],
            'selectedStatus' => $extraFilters['status'],
            'todoCounts' => $todoCounts,
        ]);
    }

    /** Downloads a detailed CSV summary of all reports in the selected period and filters. */
    public function exportCsv(Request $request)
    {
        $periodInfo = $this->resolvePeriodRange($request);
        $extraFilters = $this->resolveExtraFilters($request);

        $query = Report::with(['barangay', 'user', 'collector', 'truck', 'latestSubmission'])->latest('id');
        $this->applyReportFilters(
            $query,
            $periodInfo['start'],
            $periodInfo['end'],
            $extraFilters['barangayId'],
            $extraFilters['status']
        );
        $reports = $query->get();

        $fileName = 'ecowatch-'.$periodInfo['period'].'-report.csv';
        $headers = ['Content-Type' => 'text/csv; charset=UTF-8'];

        return response()->streamDownload(function () use ($reports) {
            $output = fopen('php://output', 'w');
            // Write UTF-8 BOM so Microsoft Excel reads text cleanly.
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, [
                'Report ID',
                'Date',
                'Barangay',
                'Category',
                'Location',
                'Status',
                'Collector',
                'Assigned Truck',
                'Reporter',
                'Reporter Role',
                'Rating (1-5)',
                'Feedback Comment',
            ]);

            foreach ($reports as $report) {
                $barangayName = 'Unknown';
                if ($report->barangay) {
                    $barangayName = $report->barangay->name;
                }
                $collectorName = 'Unassigned';
                if ($report->collector) {
                    $collectorName = $report->collector->name;
                }
                $truckLabel = 'Unassigned';
                if ($report->truck) {
                    $truckLabel = $report->truck->label;
                }
                $reporterName = 'Unknown';
                $reporterRole = '';
                if ($report->user) {
                    $reporterName = $report->user->name;
                    $reporterRole = $report->user->roleLabel();
                }

                $ratingValue = '';
                $currentRating = $report->current_rating;
                if ($currentRating) {
                    $ratingValue = $currentRating.' out of 5';
                }

                $commentValue = '';
                $currentComment = $report->current_comment;
                if ($currentComment) {
                    $commentValue = $currentComment;
                }

                fputcsv($output, [
                    $report->code,
                    $report->created_at->format('M d, Y (D)'),
                    $barangayName,
                    $report->category,
                    $report->location_text,
                    $report->status,
                    $collectorName,
                    $truckLabel,
                    $reporterName,
                    $reporterRole,
                    $ratingValue,
                    $commentValue,
                ]);
            }
            fclose($output);
        }, $fileName, $headers);
    }
}

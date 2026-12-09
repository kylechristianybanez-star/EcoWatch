<?php

namespace App\Http\Controllers\Cgso;

use App\Http\Controllers\Controller;
use App\Models\Report;
use App\Models\Schedule;
use App\Models\Truck;
use App\Models\TruckRoute;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Summary stats and charts for the CGSO dashboard. */
class DashboardController extends Controller
{
    /** Resolves Weekly, Monthly, Yearly, or All-Time date boundaries from query input. */
    private function resolvePeriodRange(Request $request): array
    {
        $period = $request->query('period');
        if (! in_array($period, ['weekly', 'monthly', 'yearly'], true)) {
            $period = 'all';
        }

        $now = now();
        $weekDate = $now->toDateString();
        $monthValue = $now->format('Y-m');
        $yearValue = $now->format('Y');

        if ($period === 'weekly') {
            $rawWeek = $request->query('week_date');
            $ref = $now->copy();
            if (is_string($rawWeek) && $rawWeek !== '') {
                try {
                    $ref = Carbon::createFromFormat('Y-m-d', $rawWeek);
                } catch (\Exception $error) {
                    $ref = $now->copy();
                }
            }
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
            ];
        }

        if ($period === 'monthly') {
            $rawMonth = $request->query('month');
            $ref = $now->copy();
            if (is_string($rawMonth) && $rawMonth !== '') {
                try {
                    $ref = Carbon::createFromFormat('Y-m', $rawMonth);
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
        ];
    }

    /** Builds period summary counts, chart breakdowns, and report rows. */
    private function buildPeriodSummary(?Carbon $start, ?Carbon $end): array
    {
        $baseQuery = Report::query();
        if ($start && $end) {
            $baseQuery->whereBetween('created_at', [$start, $end]);
        }

        $total = (clone $baseQuery)->count();
        $resolved = (clone $baseQuery)
            ->whereIn('status', ['Resolved', 'Closed'])
            ->count();
        $inProgress = (clone $baseQuery)
            ->whereIn('status', ['Assigned', 'In Progress', 'For Verification', 'Reopened'])
            ->count();
        $pending = (clone $baseQuery)
            ->whereIn('status', ['Pending', 'Not Resolved'])
            ->count();
        $rate = 0;
        if ($total > 0) {
            $rate = round($resolved / $total * 100);
        }

        $byCategoryQuery = Report::selectRaw('category, count(*) as total')->groupBy('category');
        if ($start && $end) {
            $byCategoryQuery->whereBetween('created_at', [$start, $end]);
        }
        $byCategory = $byCategoryQuery->pluck('total', 'category');

        $byBarangayQuery = Report::join('barangays', 'barangays.id', '=', 'reports.barangay_id')
            ->selectRaw('barangays.name as name, count(*) as total')
            ->groupBy('barangays.name');
        if ($start && $end) {
            $byBarangayQuery->whereBetween('reports.created_at', [$start, $end]);
        }
        $byBarangay = $byBarangayQuery->pluck('total', 'name');

        $rowsQuery = Report::with(['barangay', 'user', 'collector'])->latest('id');
        if ($start && $end) {
            $rowsQuery->whereBetween('created_at', [$start, $end]);
        }
        $rows = $rowsQuery->take(50)->get();

        return [
            'summary' => [
                'total' => $total,
                'resolved' => $resolved,
                'in_progress' => $inProgress,
                'pending' => $pending,
                'resolution_rate' => $rate,
            ],
            'byCategory' => $byCategory,
            'byBarangay' => $byBarangay,
            'rows' => $rows,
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
        $periodData = $this->buildPeriodSummary($periodInfo['start'], $periodInfo['end']);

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
            'summaryRows' => $periodData['rows'],
            'byCategory' => $periodData['byCategory'],
            'byBarangay' => $periodData['byBarangay'],
            'todoCounts' => $todoCounts,
        ]);
    }

    /** Downloads a CSV summary of all reports in the selected period. */
    public function exportCsv(Request $request)
    {
        $periodInfo = $this->resolvePeriodRange($request);
        $start = $periodInfo['start'];
        $end = $periodInfo['end'];

        $query = Report::with(['barangay', 'user', 'collector'])->latest('id');
        if ($start && $end) {
            $query->whereBetween('created_at', [$start, $end]);
        }
        $reports = $query->get();

        $fileName = 'ecowatch-'.$periodInfo['period'].'-report.csv';
        $headers = ['Content-Type' => 'text/csv; charset=UTF-8'];

        return response()->streamDownload(function () use ($reports) {
            $output = fopen('php://output', 'w');
            fputcsv($output, [
                'Report ID',
                'Date',
                'Barangay',
                'Category',
                'Location',
                'Status',
                'Collector',
                'Reporter',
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
                $reporterName = 'Unknown';
                if ($report->user) {
                    $reporterName = $report->user->name;
                }

                fputcsv($output, [
                    $report->code,
                    $report->created_at->format('Y-m-d'),
                    $barangayName,
                    $report->category,
                    $report->location_text,
                    $report->status,
                    $collectorName,
                    $reporterName,
                ]);
            }
            fclose($output);
        }, $fileName, $headers);
    }
}

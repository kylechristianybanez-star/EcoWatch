<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Barangay;
use App\Models\Report;
use App\Models\Schedule;
use App\Models\TruckRoute;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Shared portal controller for Residents and Barangay Officials. */
class CitizenController extends Controller
{
    public function dashboard(Request $request)
    {
        $user = $request->user();

        // Show only schedules with intact truck, barangay, and route links.
        $schedules = Schedule::usable()->with(['truck.collector', 'route'])
            ->where('barangay_id', $user->barangay_id)
            ->where('is_active', true)
            ->get();

        $recentReports = Report::where('user_id', $user->id)->latest('id')->take(3)->get();
        $myReportCount = Report::where('user_id', $user->id)->count();
        $myResolvedCount = Report::where('user_id', $user->id)
            ->whereIn('status', ['Resolved', 'Closed'])
            ->count();
        $announcements = Announcement::orderByDesc('published_on')
            ->orderByDesc('id')
            ->take(2)
            ->get();

        // Officials also see today's collection progress and stats for their barangay.
        $barangayRoutes = collect();
        $barangayReportCount = 0;
        $barangayPendingCount = 0;
        if ($user->role === 'official') {
            $barangayRoutes = TruckRoute::usable()
                ->with(['truck', 'areas'])
                ->where('barangay_id', $user->barangay_id)
                ->get();
            if ($user->barangay_id) {
                $barangayReportCount = Report::where('barangay_id', $user->barangay_id)->count();
                $barangayPendingCount = Report::where('barangay_id', $user->barangay_id)
                    ->whereNotIn('status', ['Resolved', 'Closed'])
                    ->count();
            }
        }

        return view('citizen.dashboard', [
            'role' => $user->role,
            'schedules' => $schedules,
            'recentReports' => $recentReports,
            'myReportCount' => $myReportCount,
            'myResolvedCount' => $myResolvedCount,
            'barangayReportCount' => $barangayReportCount,
            'barangayPendingCount' => $barangayPendingCount,
            'announcements' => $announcements,
            'barangayRoutes' => $barangayRoutes,
        ]);
    }

    public function reports(Request $request)
    {
        $user = $request->user();
        $relations = ['logs', 'truck', 'barangay', 'user', 'collector', 'latestSubmission'];

        // 10 reports per page, newest first.
        $reports = Report::with($relations)
            ->where('user_id', $user->id)
            ->latest('id')
            ->paginate(10)
            ->withQueryString();

        // Officials also see other reports in their barangay (separate pager + filter).
        $barangayReports = null;
        $barangaySearch = '';
        $barangayStatus = '';
        if ($user->role === 'official') {
            $barangayQuery = Report::with($relations)
                ->where('barangay_id', $user->barangay_id)
                ->where('user_id', '!=', $user->id)
                ->latest('id');

            $rawSearch = $request->query('barangay_search');
            if (is_string($rawSearch) && trim($rawSearch) !== '') {
                $barangaySearch = trim($rawSearch);
                $barangayQuery->where(function ($inner) use ($barangaySearch) {
                    $inner->where('code', 'like', '%'.$barangaySearch.'%')
                        ->orWhere('location_text', 'like', '%'.$barangaySearch.'%')
                        ->orWhereHas('user', function ($userQuery) use ($barangaySearch) {
                            $userQuery->where('name', 'like', '%'.$barangaySearch.'%');
                        });
                });
            }

            $rawStatus = $request->query('barangay_status');
            if (is_string($rawStatus) && in_array($rawStatus, Report::STATUSES, true)) {
                $barangayStatus = $rawStatus;
                $barangayQuery->where('status', $barangayStatus);
            }

            $barangayReports = $barangayQuery
                ->paginate(10, ['*'], 'barangay_page')
                ->withQueryString();
        }

        return view('citizen.reports', [
            'role' => $user->role,
            'reports' => $reports,
            'barangayReports' => $barangayReports,
            'barangaySearch' => $barangaySearch,
            'barangayStatus' => $barangayStatus,
        ]);
    }

    public function create(Request $request)
    {
        return view('citizen.create', [
            'role' => $request->user()->role,
            'barangays' => Barangay::orderBy('name')->get(),
            'selected' => $request->user()->barangay_id,
            // Prevent duplicate submissions per form load.
            'submissionToken' => (string) Str::uuid(),
        ]);
    }

    /** Validates waste report fields, photo, map pin, and token. */
    private function validateStoreRequest(Request $request): array
    {
        return $request->validate([
            'category' => 'required|in:'.implode(',', Report::CATEGORIES),
            'barangay_id' => 'required|exists:barangays,id',
            'location_text' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'photo' => 'required|'.self::PHOTO_RULE,
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
            'submission_token' => 'required|uuid',
        ], [
            'lat.required' => 'Please click the map to drop a pin on the problem location.',
            'photo.required' => 'Please upload a photo of the waste problem.',
            'photo.image' => 'The report photo must be a real image (JPG, PNG or WEBP).',
        ]);
    }

    /** Generates a unique public report code from the database id. */
    private function generateUniqueReportCode(int $reportId): string
    {
        $code = 'RPT-'.(1000 + $reportId);
        if (Report::where('code', $code)->exists()) {
            $code = $code.'-'.$reportId;
        }

        return $code;
    }

    public function store(Request $request)
    {
        $user = $request->user();

        if ($user->role === 'official' && $user->barangay_id) {
            if ($request->filled('barangay_id')
                && (int) $request->input('barangay_id') !== (int) $user->barangay_id
            ) {
                $officialMsg = 'As a barangay official, you can only report for your assigned barangay.';

                return back()
                    ->withInput()
                    ->withErrors(['barangay_id' => $officialMsg]);
            }

            $request->merge(['barangay_id' => $user->barangay_id]);
        }

        $data = $this->validateStoreRequest($request);

        // Ignore duplicate submissions sharing the same token.
        $existing = Report::where('submission_token', $data['submission_token'])->first();
        if ($existing) {
            return redirect()
                ->route($user->role.'.reports')
                ->with('success', 'Report '.$existing->code.' was already submitted.');
        }

        $photoPath = $this->storePhoto($request->file('photo'), 'reports');

        $description = null;
        if (isset($data['description'])) {
            $description = $data['description'];
        }

        DB::beginTransaction();
        try {
            // Auto-fill code, reporter, and initial Pending status.
            $report = Report::create([
                'code' => 'TEMP-'.uniqid(),
                'category' => $data['category'],
                'barangay_id' => $data['barangay_id'],
                'user_id' => $user->id,
                'location_text' => $data['location_text'],
                'description' => $description,
                'lat' => $data['lat'],
                'lng' => $data['lng'],
                'photo_path' => $photoPath,
                'status' => 'Pending',
                'submission_token' => $data['submission_token'],
            ]);

            $report->update(['code' => $this->generateUniqueReportCode($report->id)]);

            if ($user->role === 'official') {
                $report->addLog('Pending', 'Report submitted by barangay official.');
            } else {
                $report->addLog('Pending', 'Report submitted by resident.');
            }
            DB::commit();
        } catch (\Exception $error) {
            DB::rollBack();
            $this->deletePhoto($photoPath);

            // Handle concurrent duplicate submits hitting the unique token index.
            $saved = Report::where('submission_token', $data['submission_token'])->first();
            if ($saved) {
                return redirect()
                    ->route($user->role.'.reports')
                    ->with('success', 'Report '.$saved->code.' was already submitted.');
            }

            return back()
                ->withInput()
                ->withErrors(['category' => 'The report could not be saved. Please try again.']);
        }

        $submittedMessage = 'Report '.$report->code.' submitted. The CGSO will review it.';

        return redirect()->route($user->role.'.reports')->with('success', $submittedMessage);
    }

    /** Saves resident feedback; updates status only after CGSO resolves the report. */
    public function feedback(Request $request, Report $report)
    {
        if ($report->user_id !== $request->user()->id) {
            abort(403);
        }

        $feedbackStatuses = ['For Verification', 'Resolved', 'Not Resolved'];
        if (! in_array($report->status, $feedbackStatuses)) {
            return back()->with('error', 'You can only give feedback after the collector submits the cleanup.');
        }

        $validator = Validator::make(
            $request->all(),
            [
                'resolved' => 'required|in:yes,no',
                'feedback_rating' => 'required|integer|min:1|max:5',
                'feedback_comment' => 'required|string|min:3|max:500',
            ],
            [
                'feedback_rating.required' => 'Please select a star rating (1 to 5 stars).',
                'feedback_comment.required' => 'Please write a short comment about the cleanup.',
                'feedback_comment.min' => 'Please write at least 3 characters for your comment.',
            ]
        );

        if ($validator->fails()) {
            return back()
                ->withErrors($validator)
                ->withInput()
                ->with('open', $report->id);
        }

        $data = $validator->validated();
        $rating = (int) $data['feedback_rating'];
        $comment = trim($data['feedback_comment']);

        // Older reports without cleanup submissions cannot be linked to feedback.
        $latestSubmission = $report->latestSubmission;
        $submissionId = null;
        if ($latestSubmission) {
            $submissionId = $latestSubmission->id;
        }

        $answer = 'Not Resolved';
        if ($data['resolved'] === 'yes') {
            $answer = 'Resolved';
        }

        DB::beginTransaction();
        try {
            $locked = Report::lockForUpdate()->find($report->id);
            if (! in_array($locked->status, $feedbackStatuses)) {
                DB::rollBack();

                return back()->with('error', $report->code.' changed in the meantime. Please open it again.');
            }

            // Keep For Verification unchanged; after Resolved, Yes closes and No reopens.
            $newStatus = $locked->status;
            $canCloseReport = $locked->status === 'Resolved' || $locked->status === 'Not Resolved';
            if ($answer === 'Not Resolved' && $locked->status === 'Resolved') {
                $newStatus = 'Not Resolved';
            } elseif ($answer === 'Resolved' && $canCloseReport) {
                $newStatus = 'Closed';
            }

            $locked->update([
                'status' => $newStatus,
                'resident_feedback' => $answer,
                'feedback_rating' => $rating,
                'feedback_comment' => $comment,
                'feedback_at' => now(),
                'feedback_review_id' => $submissionId,
                'feedback_reviewed_at' => null,
                'feedback_followup_note' => null,
            ]);

            $ratingNote = '';
            if ($rating !== null) {
                $ratingNote = ' (Rating: '.$rating.'/5)';
            }

            if ($answer === 'Resolved') {
                if ($locked->status === 'Closed') {
                    $locked->addLog('Closed', 'Resident confirmed the problem is resolved. The report is closed.'.$ratingNote);
                } else {
                    $locked->addLog($locked->status, 'Resident feedback: the problem is resolved.'.$ratingNote);
                }
            } else {
                $notResolvedLog = 'Resident feedback: the problem is still not resolved. '
                    .'The CGSO Administrator will review it.'.$ratingNote;
                $locked->addLog($locked->status, $notResolvedLog);
            }
            DB::commit();
        } catch (\Exception $error) {
            DB::rollBack();

            return back()->with('error', 'Your feedback could not be saved. Please try again.');
        }

        if ($answer === 'Not Resolved') {
            $sentMessage = 'Thank you. Your feedback for '.$report->code
                .' was sent to the CGSO Administrator, who will review it.';

            return back()->with('success', $sentMessage);
        }
        if ($newStatus === 'Closed') {
            return back()->with('success', 'Thank you! '.$report->code.' is now closed.');
        }

        return back()->with('success', 'Thank you for your feedback on '.$report->code.'.');
    }

    /** Shows edit form for the reporter's own Pending report. */
    public function edit(Request $request, Report $report)
    {
        $user = $request->user();
        if ($report->user_id !== $user->id) {
            abort(403);
        }
        if ($report->status !== 'Pending') {
            return redirect()
                ->route($user->role.'.reports')
                ->with('error', 'Only Pending reports can be edited.');
        }

        return view('citizen.edit', [
            'role' => $user->role,
            'report' => $report,
            'barangays' => Barangay::orderBy('name')->get(),
        ]);
    }

    /** Updates the reporter's own Pending report. */
    public function update(Request $request, Report $report)
    {
        $user = $request->user();
        if ($report->user_id !== $user->id) {
            abort(403);
        }
        if ($report->status !== 'Pending') {
            return redirect()
                ->route($user->role.'.reports')
                ->with('error', 'Only Pending reports can be edited.');
        }

        if ($user->role === 'official' && $user->barangay_id) {
            if ($request->filled('barangay_id')
                && (int) $request->input('barangay_id') !== (int) $user->barangay_id
            ) {
                $officialMsg = 'As a barangay official, you can only report for your assigned barangay.';

                return back()->withInput()->withErrors(['barangay_id' => $officialMsg]);
            }
            $request->merge(['barangay_id' => $user->barangay_id]);
        }

        $data = $request->validate([
            'category' => 'required|in:'.implode(',', Report::CATEGORIES),
            'barangay_id' => 'required|exists:barangays,id',
            'location_text' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'photo' => 'nullable|'.self::PHOTO_RULE,
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
        ], [
            'lat.required' => 'Please click the map to drop a pin on the problem location.',
            'photo.image' => 'The report photo must be a real image (JPG, PNG or WEBP).',
        ]);

        $description = null;
        if (isset($data['description'])) {
            $description = $data['description'];
        }

        $oldPhotoPath = $report->photo_path;
        $newPhotoPath = null;
        if ($request->hasFile('photo')) {
            $newPhotoPath = $this->storePhoto($request->file('photo'), 'reports');
        }

        DB::beginTransaction();
        try {
            $locked = Report::lockForUpdate()->find($report->id);
            if (! $locked || $locked->status !== 'Pending') {
                DB::rollBack();
                $this->deletePhoto($newPhotoPath);

                return redirect()
                    ->route($user->role.'.reports')
                    ->with('error', $report->code.' is no longer Pending and cannot be edited.');
            }

            $updateData = [
                'category' => $data['category'],
                'barangay_id' => $data['barangay_id'],
                'location_text' => $data['location_text'],
                'description' => $description,
                'lat' => $data['lat'],
                'lng' => $data['lng'],
            ];
            if ($newPhotoPath) {
                $updateData['photo_path'] = $newPhotoPath;
            }
            $locked->update($updateData);
            $locked->addLog('Pending', 'Report details updated by reporter.');
            DB::commit();
        } catch (\Exception $error) {
            DB::rollBack();
            $this->deletePhoto($newPhotoPath);

            return back()->withInput()->with('error', 'The report could not be updated. Please try again.');
        }

        if ($newPhotoPath && $oldPhotoPath) {
            $this->deletePhoto($oldPhotoPath);
        }

        return redirect()
            ->route($user->role.'.reports')
            ->with('success', $report->code.' was updated.');
    }

    /** Cancels and deletes the reporter's own Pending report. */
    public function destroy(Request $request, Report $report)
    {
        $user = $request->user();
        if ($report->user_id !== $user->id) {
            abort(403);
        }
        if ($report->status !== 'Pending') {
            return redirect()
                ->route($user->role.'.reports')
                ->with('error', 'Only Pending reports can be cancelled.');
        }

        $reportCode = $report->code;
        $photoPath = $report->photo_path;

        DB::beginTransaction();
        try {
            $locked = Report::lockForUpdate()->find($report->id);
            if (! $locked || $locked->status !== 'Pending') {
                DB::rollBack();

                return redirect()
                    ->route($user->role.'.reports')
                    ->with('error', $reportCode.' is no longer Pending and cannot be cancelled.');
            }
            $locked->delete();
            DB::commit();
        } catch (\Exception $error) {
            DB::rollBack();

            return back()->with('error', 'The report could not be cancelled. Please try again.');
        }

        if ($photoPath) {
            $this->deletePhoto($photoPath);
        }

        return redirect()
            ->route($user->role.'.reports')
            ->with('success', 'Report '.$reportCode.' was cancelled.');
    }
}

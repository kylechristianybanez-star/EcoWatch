<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\CollectionNote;
use App\Models\CrewDailyDeployment;
use App\Models\Report;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\FreshDatabase;
use Tests\TestCase;

class FlowFixesTest extends TestCase
{
    use FreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function loginAs(string $email)
    {
        return $this->actingAs(User::where('email', $email)->firstOrFail());
    }

    public function test_cgso_can_restore_not_resolved_report_back_to_resolved_on_feedback_review(): void
    {
        $report = Report::where('status', 'Resolved')->firstOrFail();
        $this->actingAs($report->user)->post("/resident/reports/{$report->id}/feedback", [
            'resolved' => 'no',
            'feedback_rating' => 2,
            'feedback_comment' => 'Trash still present on corner',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Not Resolved', $report->fresh()->status);

        $admin = $this->loginAs('admin@ecowatch.com');
        $response = $admin->post("/cgso/reports/{$report->id}/feedback-review", [
            'followup_note' => 'CGSO inspected and verified it is clean.',
            'mark_resolved' => '1',
        ]);
        $response->assertSessionHasNoErrors();

        $fresh = $report->fresh();
        $this->assertSame('Resolved', $fresh->status);
        $this->assertNotNull($fresh->feedback_reviewed_at);
    }

    public function test_assign_blocks_maintenance_driver_and_links_backup_collectors_truck(): void
    {
        $report = Report::where('status', 'Pending')->firstOrFail();
        $maintenanceTruck = Truck::where('status', 'Maintenance')->firstOrFail();
        $maintenanceDriver = $maintenanceTruck->collector;
        $this->assertNotNull($maintenanceDriver);

        $admin = $this->loginAs('admin@ecowatch.com');
        $blocked = $admin->post("/cgso/reports/{$report->id}/assign", [
            'collector_id' => $maintenanceDriver->id,
        ]);
        $blocked->assertSessionHasErrors('collector_id');
        $this->assertSame('Pending', $report->fresh()->status);

        $activeTruck = Truck::where('status', '!=', 'Maintenance')->firstOrFail();
        $backupCollector = User::create([
            'name' => 'Backup Driver Test',
            'email' => 'backup.assign@ecowatch.com',
            'password' => 'collector123',
            'role' => 'collector',
            'is_active' => true,
        ]);
        $activeTruck->update(['backup_collector_id' => $backupCollector->id]);

        $assigned = $admin->post("/cgso/reports/{$report->id}/assign", [
            'collector_id' => $backupCollector->id,
        ]);
        $assigned->assertSessionHasNoErrors();

        $fresh = $report->fresh();
        $this->assertSame($backupCollector->id, $fresh->collector_id);
        $this->assertSame($activeTruck->id, $fresh->assigned_truck_id);
    }

    public function test_setting_truck_to_maintenance_clears_todays_covering_helpers(): void
    {
        $truckOne = Truck::where('truck_code', 'TRUCK-001')->firstOrFail();
        $truckTwo = Truck::where('truck_code', 'TRUCK-002')->firstOrFail();
        $helper = $truckTwo->crewMembers()->firstOrFail();

        $admin = $this->loginAs('admin@ecowatch.com');
        $admin->post("/cgso/collections/crew/{$helper->id}", [
            'status' => 'Present',
            'assigned_truck_id' => $truckOne->id,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('crew_daily_deployments', [
            'truck_crew_member_id' => $helper->id,
            'assigned_truck_id' => $truckOne->id,
        ]);

        $admin->patch("/cgso/trucks/{$truckOne->id}/status", ['status' => 'Maintenance'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('crew_daily_deployments', [
            'truck_crew_member_id' => $helper->id,
            'assigned_truck_id' => $truckOne->id,
        ]);
    }

    public function test_collector_sees_absent_warning_and_map_pin_link(): void
    {
        $truckOne = Truck::where('truck_code', 'TRUCK-001')->firstOrFail();
        $driver = $truckOne->collector;
        $report = Report::where('status', 'Pending')->firstOrFail();

        $admin = $this->loginAs('admin@ecowatch.com');
        $admin->post("/cgso/reports/{$report->id}/assign", [
            'collector_id' => $driver->id,
        ])->assertSessionHasNoErrors();

        $admin->post("/cgso/collections/trucks/{$truckOne->id}/driver-status", [
            'status' => 'Absent',
        ])->assertSessionHasNoErrors();

        $collectorPage = $this->loginAs($driver->email)->get('/collector/dashboard');
        $collectorPage->assertOk();
        $collectorPage->assertSee('You are marked Absent for today on '.$truckOne->label.'.');
        $collectorPage->assertSee('Open Pin on Map');
        $collectorPage->assertSee('mlat='.$report->lat, false);
    }

    public function test_cgso_reports_date_takes_priority_over_period_and_csv_exports(): void
    {
        $barangay = Barangay::firstOrFail();
        $resident = User::where('role', 'resident')->firstOrFail();

        $oldReport = Report::create([
            'code' => 'RPT-CSV1',
            'submission_token' => (string) Str::uuid(),
            'category' => Report::CATEGORIES[0],
            'barangay_id' => $barangay->id,
            'user_id' => $resident->id,
            'location_text' => 'CSV Test Corner',
            'lat' => 9.788,
            'lng' => 125.495,
            'status' => 'Pending',
            'photo_path' => 'img/sample-proof.png',
        ]);
        $oldReport->created_at = Carbon::parse('2026-04-10 08:30:00');
        $oldReport->save();

        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00'));
        try {
            $admin = $this->loginAs('admin@ecowatch.com');

            $dashboard = $admin->get('/cgso/dashboard');
            $dashboard->assertOk();
            $dashboard->assertSee('Pending / Not Resolved');
            $dashboard->assertSee('Export CSV');

            $filtered = $admin->get('/cgso/reports?date=2026-04-10&period=weekly');
            $filtered->assertOk();
            $filtered->assertSee('RPT-CSV1');

            $csv = $admin->get('/cgso/dashboard/export?period=monthly&month=2026-04');
            $csv->assertOk();
            $csv->assertHeader('content-type', 'text/csv; charset=UTF-8');
            $body = $csv->streamedContent();
            $this->assertStringContainsString('RPT-CSV1', $body);
            $this->assertStringContainsString('CSV Test Corner', $body);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_reporter_can_edit_and_cancel_own_pending_report_only(): void
    {
        Storage::fake('public');

        $sanJuan = Barangay::where('name', 'San Juan')->firstOrFail();
        $washington = Barangay::where('name', 'Washington')->firstOrFail();
        $official = $this->loginAs('official.sanjuan@ecowatch.com');

        $official->post('/official/reports', [
            'category' => Report::CATEGORIES[0],
            'barangay_id' => $sanJuan->id,
            'location_text' => 'Initial Corner',
            'description' => 'Initial note',
            'photo' => UploadedFile::fake()->image('p1.jpg'),
            'lat' => 9.789,
            'lng' => 125.495,
            'submission_token' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        $report = Report::where('location_text', 'Initial Corner')->firstOrFail();

        $editPage = $official->get("/official/reports/{$report->id}/edit");
        $editPage->assertOk();
        $editPage->assertSee($report->code);
        $editPage->assertDontSee('>Washington<', false);

        // Tampering barangay_id on edit is rejected for barangay officials.
        $official->put("/official/reports/{$report->id}", [
            'category' => Report::CATEGORIES[1],
            'barangay_id' => $washington->id,
            'location_text' => 'Updated Corner',
            'lat' => 9.790,
            'lng' => 125.496,
        ])->assertSessionHasErrors('barangay_id');

        // Valid edit updates details while keeping status Pending.
        $official->put("/official/reports/{$report->id}", [
            'category' => Report::CATEGORIES[1],
            'barangay_id' => $sanJuan->id,
            'location_text' => 'Updated Corner',
            'description' => 'Updated note',
            'lat' => 9.790,
            'lng' => 125.496,
        ])->assertSessionHasNoErrors();

        $fresh = $report->fresh();
        $this->assertSame('Updated Corner', $fresh->location_text);
        $this->assertSame(Report::CATEGORIES[1], $fresh->category);

        // Resident cannot edit or cancel someone else's report.
        $this->loginAs('resident@ecowatch.com')
            ->delete("/resident/reports/{$report->id}")
            ->assertForbidden();

        // Owner can cancel while Pending.
        $this->loginAs('official.sanjuan@ecowatch.com')
            ->delete("/official/reports/{$report->id}")
            ->assertSessionHasNoErrors();
        $this->assertNull(Report::find($report->id));
    }

    public function test_official_dashboard_stats_barangay_filter_notes_filter_and_badges(): void
    {
        $sanJuan = Barangay::where('name', 'San Juan')->firstOrFail();
        $resident = User::where('role', 'resident')->firstOrFail();

        Report::create([
            'code' => 'RPT-SJ99',
            'submission_token' => (string) Str::uuid(),
            'category' => Report::CATEGORIES[0],
            'barangay_id' => $sanJuan->id,
            'user_id' => $resident->id,
            'location_text' => 'San Juan Boulevard',
            'lat' => 9.788,
            'lng' => 125.495,
            'status' => 'Pending',
            'photo_path' => 'img/sample-proof.png',
        ]);

        $official = $this->loginAs('official.sanjuan@ecowatch.com');
        $dashboard = $official->get('/official/dashboard');
        $dashboard->assertOk();
        $dashboard->assertSee('Barangay Reports');
        $dashboard->assertSee('Barangay Unresolved');

        $filteredBarangay = $official->get('/official/reports?barangay_search=RPT-SJ99&barangay_status=Pending');
        $filteredBarangay->assertOk();
        $filteredBarangay->assertSee('RPT-SJ99');

        $truckOne = Truck::where('truck_code', 'TRUCK-001')->firstOrFail();
        $truckTwo = Truck::where('truck_code', 'TRUCK-002')->firstOrFail();
        CollectionNote::create([
            'truck_id' => $truckOne->id,
            'user_id' => $truckOne->collector_id,
            'note' => 'Heavy load on Truck 1 note',
            'truck_label' => $truckOne->label,
        ]);
        CollectionNote::create([
            'truck_id' => $truckTwo->id,
            'user_id' => $truckTwo->collector_id,
            'note' => 'Other note on Truck 2',
            'truck_label' => $truckTwo->label,
        ]);

        $admin = $this->loginAs('admin@ecowatch.com');
        $notesPage = $admin->get('/cgso/collections?note_truck_id='.$truckOne->id);
        $notesPage->assertOk();
        $notesPage->assertSee('Heavy load on Truck 1 note');
        $notesPage->assertDontSee('Other note on Truck 2');
        $notesPage->assertSee('nav-badge');
    }

    public function test_resident_can_submit_star_rating_and_comment_and_cgso_and_collector_see_it(): void
    {
        $resolved = Report::where('status', 'Resolved')->firstOrFail();

        // Missing rating and comment should fail validation and keep the report Resolved.
        $this->actingAs($resolved->user)->post("/resident/reports/{$resolved->id}/feedback", [
            'resolved' => 'yes',
        ])->assertSessionHasErrors(['feedback_rating', 'feedback_comment']);
        $this->assertSame('Resolved', $resolved->fresh()->status);

        $this->actingAs($resolved->user)->post("/resident/reports/{$resolved->id}/feedback", [
            'resolved' => 'yes',
            'feedback_rating' => 5,
            'feedback_comment' => 'Fast response and spotless sidewalk!',
        ])->assertSessionHasNoErrors();

        $fresh = $resolved->fresh();
        $this->assertSame('Closed', $fresh->status);
        $this->assertSame(5, $fresh->feedback_rating);
        $this->assertSame('Fast response and spotless sidewalk!', $fresh->feedback_comment);
        $this->assertSame('★★★★★', $fresh->starsText());

        $this->actingAs($resolved->user)->get('/resident/reports?open='.$resolved->id)
            ->assertOk()
            ->assertSee('★★★★★')
            ->assertSee('Fast response and spotless sidewalk!');

        $this->loginAs('admin@ecowatch.com')->get('/cgso/reports?open='.$resolved->id)
            ->assertOk()
            ->assertSee('5/5')
            ->assertSee('Fast response and spotless sidewalk!');

        $this->actingAs($resolved->collector)->get('/collector/dashboard')
            ->assertOk()
            ->assertSee('★★★★★')
            ->assertSee('Fast response and spotless sidewalk!');
    }

    public function test_cgso_detailed_report_supports_today_and_custom_from_to_date_range_with_breakdowns_and_csv(): void
    {
        $sanJuan = Barangay::where('name', 'San Juan')->firstOrFail();
        $washington = Barangay::where('name', 'Washington')->firstOrFail();
        $resident = User::where('email', 'resident@ecowatch.com')->firstOrFail();
        $juan = User::where('email', 'collector@ecowatch.com')->firstOrFail();
        $truckOne = Truck::where('truck_code', 'TRUCK-001')->firstOrFail();

        $inRange = Report::create([
            'code' => 'RPT-RNG1',
            'submission_token' => (string) Str::uuid(),
            'category' => Report::CATEGORIES[0],
            'barangay_id' => $sanJuan->id,
            'user_id' => $resident->id,
            'collector_id' => $juan->id,
            'assigned_truck_id' => $truckOne->id,
            'location_text' => 'Range Inside St.',
            'lat' => 9.789,
            'lng' => 125.490,
            'status' => 'Closed',
            'resident_feedback' => 'Resolved',
            'feedback_rating' => 4,
            'feedback_comment' => 'Great job crew',
            'photo_path' => 'img/sample-proof.png',
        ]);
        $inRange->timestamps = false;
        $inRange->created_at = Carbon::parse('2026-12-08 09:00:00');
        $inRange->updated_at = Carbon::parse('2026-12-08 09:00:00');
        $inRange->save();

        $outOfRange = Report::create([
            'code' => 'RPT-RNG2',
            'submission_token' => (string) Str::uuid(),
            'category' => Report::CATEGORIES[1],
            'barangay_id' => $washington->id,
            'user_id' => $resident->id,
            'location_text' => 'Range Outside St.',
            'lat' => 9.790,
            'lng' => 125.495,
            'status' => 'Pending',
            'photo_path' => 'img/sample-proof.png',
        ]);
        $outOfRange->timestamps = false;
        $outOfRange->created_at = Carbon::parse('2026-12-01 09:00:00');
        $outOfRange->updated_at = Carbon::parse('2026-12-01 09:00:00');
        $outOfRange->save();

        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00'));
        try {
            $admin = $this->loginAs('admin@ecowatch.com');

            $custom = $admin->get('/cgso/dashboard?period=custom&date_from=2026-12-06&date_to=2026-12-11');
            $custom->assertOk();
            $custom->assertSee('Detailed Report (Dec 6, 2026 - Dec 11, 2026)');
            $custom->assertSee('RPT-RNG1');
            $custom->assertSee('Maria Clara');
            $custom->assertSee('Resident');
            $custom->assertSee('Juan Dela Cruz');
            $custom->assertSee('Truck #01');
            $custom->assertSee('Great job crew');
            $custom->assertDontSee('RPT-RNG2');

            $daily = $admin->get('/cgso/dashboard?period=daily');
            $daily->assertOk();
            $daily->assertSee('Today (Dec 11, 2026)');

            $csv = $admin->get('/cgso/dashboard/export?period=custom&date_from=2026-12-06&date_to=2026-12-11&barangay_id='.$sanJuan->id);
            $csv->assertOk();
            $body = $csv->streamedContent();
            $this->assertStringContainsString('RPT-RNG1', $body);
            $this->assertStringContainsString('Dec 08, 2026 (Tue)', $body);
            $this->assertStringContainsString('Great job crew', $body);
            $this->assertStringContainsString('4 out of 5', $body);
            $this->assertStringNotContainsString('RPT-RNG2', $body);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_cgso_approval_remarks_display_for_collector_and_cgso(): void
    {
        $report = Report::where('code', 'RPT-1001')->firstOrFail();

        $admin = $this->loginAs('admin@ecowatch.com');
        $admin->post("/cgso/reports/{$report->id}/approve", [
            'remarks' => 'Great work clearing the corner bin quickly!',
        ])->assertSessionHasNoErrors();

        $this->actingAs($report->collector)->get('/collector/dashboard')
            ->assertOk()
            ->assertSee('CGSO Note:')
            ->assertSee('Great work clearing the corner bin quickly!');

        $this->loginAs('admin@ecowatch.com')->get('/cgso/reports?open='.$report->id)
            ->assertOk()
            ->assertSee('CGSO Approval Note:')
            ->assertSee('Great work clearing the corner bin quickly!');
    }

    public function test_reopened_and_resubmitted_report_hides_stale_rating_comment_and_old_approval_note(): void
    {
        // Seeded Closed report RPT-1005 links its feedback to its Submitted review.
        $seededClosed = Report::where('code', 'RPT-1005')->firstOrFail();
        $this->assertSame('Resolved', $seededClosed->current_feedback);
        $this->assertSame(5, $seededClosed->current_rating);
        $this->assertNotNull($seededClosed->current_comment);

        // Attempt #1: CGSO approves RPT-1001 with remarks, resident rates 1/5 Not Resolved.
        $report = Report::where('code', 'RPT-1001')->firstOrFail();
        $admin = $this->loginAs('admin@ecowatch.com');
        $admin->post("/cgso/reports/{$report->id}/approve", [
            'remarks' => 'Old approval note from attempt 1',
        ])->assertSessionHasNoErrors();

        $resident = User::findOrFail($report->user_id);
        $this->actingAs($resident)->post("/resident/reports/{$report->id}/feedback", [
            'resolved' => 'no',
            'feedback_rating' => 1,
            'feedback_comment' => 'Still messy from attempt 1',
        ])->assertSessionHasNoErrors();

        // Reopen and resubmit Attempt #2.
        $this->loginAs('admin@ecowatch.com')->post("/cgso/reports/{$report->id}/reopen", [
            'reopen_reason' => 'Clean again',
        ])->assertSessionHasNoErrors();

        $collector = User::findOrFail($report->collector_id);
        $this->actingAs($collector)->post("/collector/reports/{$report->id}/start")->assertSessionHasNoErrors();
        $this->actingAs($collector)->post("/collector/reports/{$report->id}/evidence", [
            'before_photo' => UploadedFile::fake()->image('before2.jpg'),
            'after_photo' => UploadedFile::fake()->image('after2.jpg'),
        ])->assertSessionHasNoErrors();

        $afterAttemptTwo = Report::with(['latestSubmission', 'latestApproval'])->findOrFail($report->id);
        $this->assertNull($afterAttemptTwo->current_feedback);
        $this->assertNull($afterAttemptTwo->current_rating);
        $this->assertNull($afterAttemptTwo->current_comment);

        $cgsoAttemptTwo = $this->loginAs('admin@ecowatch.com')->get('/cgso/reports?open='.$report->id);
        $cgsoAttemptTwo->assertOk();
        $modalStart = explode('id="rep'.$report->id.'"', $cgsoAttemptTwo->getContent())[1];
        $cgsoBeforeHistory = explode('<details class="history">', $modalStart)[0];
        $this->assertStringContainsString('No feedback yet', $cgsoBeforeHistory);
        $this->assertStringNotContainsString('Still messy from attempt 1', $cgsoBeforeHistory);
        $this->assertStringNotContainsString('<b>1/5</b>', $cgsoBeforeHistory);

        $this->actingAs($resident)->get('/resident/reports?open='.$report->id)
            ->assertOk()
            ->assertDontSee('Still messy from attempt 1');

        // Approve Attempt #2 without remarks: old Attempt #1 approval note callout must not show.
        $this->loginAs('admin@ecowatch.com')->post("/cgso/reports/{$report->id}/approve")
            ->assertSessionHasNoErrors();

        $cgsoAfterApprove = $this->loginAs('admin@ecowatch.com')->get('/cgso/reports?open='.$report->id);
        $cgsoAfterApprove->assertOk();
        $approvedModalStart = explode('id="rep'.$report->id.'"', $cgsoAfterApprove->getContent())[1];
        $approvedBeforeHistory = explode('<details class="history">', $approvedModalStart)[0];
        $this->assertStringNotContainsString('CGSO Approval Note:', $approvedBeforeHistory);
        $this->assertStringNotContainsString('Old approval note from attempt 1', $approvedBeforeHistory);

        $this->actingAs($collector)->get('/collector/dashboard')
            ->assertOk()
            ->assertDontSee('Old approval note from attempt 1');

        // Cleanup fake uploaded photos from this test.
        foreach (Report::where('id', $report->id)->get() as $row) {
            foreach (array_filter([$row->before_photo, $row->after_photo]) as $path) {
                if (str_starts_with($path, 'uploads/') && file_exists(public_path($path))) {
                    unlink(public_path($path));
                }
            }
        }
    }
}

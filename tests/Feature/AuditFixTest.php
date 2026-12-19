<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Report;
use App\Models\Schedule;
use App\Models\Truck;
use App\Models\TruckRoute;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\Concerns\FreshDatabase;
use Tests\TestCase;

class AuditFixTest extends TestCase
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

    public function test_active_replacement_official_is_shown_and_deactivated_official_can_be_edited(): void
    {
        $sanJuan = Barangay::where('name', 'San Juan')->firstOrFail();
        $oldOfficial = User::where('email', 'official.sanjuan@ecowatch.com')->firstOrFail();
        $admin = $this->loginAs('admin@ecowatch.com');

        $admin->patch("/cgso/users/{$oldOfficial->id}/deactivate")->assertSessionHasNoErrors();

        // Create a replacement official for the same barangay.
        $admin->post('/cgso/officials', [
            'barangay_id' => $sanJuan->id,
            'name' => 'New Official',
            'email' => 'new.official@ecowatch.com',
            'password' => 'Secret1234',
        ])->assertSessionHasNoErrors();

        $this->assertSame('New Official', $sanJuan->fresh()->official->name);
        $admin->get('/cgso/users')->assertOk()->assertSee('New Official');

        // Editing the deactivated official's name/phone should still succeed.
        $admin->put("/cgso/users/{$oldOfficial->id}", [
            'name' => 'Roberto Cruz Updated',
            'email' => $oldOfficial->email,
            'phone' => '09171234567',
            'barangay_id' => $sanJuan->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame('Roberto Cruz Updated', $oldOfficial->fresh()->name);
    }

    public function test_cgso_report_modal_reopens_on_validation_error(): void
    {
        $admin = $this->loginAs('admin@ecowatch.com');
        $forVerification = Report::where('code', 'RPT-1001')->firstOrFail();
        $pending = Report::where('code', 'RPT-1003')->firstOrFail();
        $resolved = Report::where('code', 'RPT-1004')->firstOrFail();

        // Reject with too-short reason keeps modal open and keeps typed value.
        $rejectResponse = $admin->followingRedirects()->from('/cgso/reports')->post("/cgso/reports/{$forVerification->id}/reject", [
            'rejection_reason' => 'abc',
        ]);
        $this->assertMatchesRegularExpression('/modal-bg\s+open/', $rejectResponse->getContent());
        $rejectResponse->assertSee('value="abc"', false);

        // Reopen with too-short reason keeps modal open.
        $reopenResponse = $admin->followingRedirects()->from('/cgso/reports')->post("/cgso/reports/{$resolved->id}/reopen", [
            'reopen_reason' => 'no',
        ]);
        $this->assertMatchesRegularExpression('/modal-bg\s+open/', $reopenResponse->getContent());

        // Assign without collector keeps modal open and keeps typed instructions.
        $assignResponse = $admin->followingRedirects()->from('/cgso/reports')->post("/cgso/reports/{$pending->id}/assign", [
            '_form' => 'assign'.$pending->id,
            'collector_id' => '',
            'instructions' => 'Bring extra sacks',
        ]);
        $this->assertMatchesRegularExpression('/modal-bg\s+open/', $assignResponse->getContent());
        $assignResponse->assertSee('value="Bring extra sacks"', false);
    }

    public function test_for_verification_report_without_collector_can_be_assigned(): void
    {
        $report = Report::where('code', 'RPT-1001')->firstOrFail();
        $report->update(['collector_id' => null]);

        $this->assertTrue($report->fresh()->canBeAssigned());

        $pedro = User::where('email', 'pedro@ecowatch.com')->firstOrFail();
        $admin = $this->loginAs('admin@ecowatch.com');
        $admin->get('/cgso/reports?needs_collector=1')->assertSee('Assign Collector');
        $admin->post("/cgso/reports/{$report->id}/assign", ['collector_id' => $pedro->id])->assertSessionHasNoErrors();

        $this->assertSame($pedro->id, $report->fresh()->collector_id);
        $this->assertSame('For Verification', $report->fresh()->status);
    }

    public function test_reverting_collecting_area_to_pending_resets_truck_to_available(): void
    {
        Carbon::setTestNow('2026-11-02 09:00:00'); // Monday
        $collector = $this->loginAs('collector@ecowatch.com');
        $truck = Truck::where('truck_code', 'TRUCK-001')->firstOrFail();
        $area = TruckRoute::where('truck_id', $truck->id)->firstOrFail()->areas()->firstOrFail();

        $collector->post("/collector/areas/{$area->id}", ['status' => 'Collecting'])->assertSessionHasNoErrors();
        $this->assertSame('On Route', $truck->fresh()->status);

        $collector->post("/collector/areas/{$area->id}", ['status' => 'Pending'])->assertSessionHasNoErrors();
        $this->assertSame('Pending', $area->fresh()->today_status);
        $this->assertSame('Available', $truck->fresh()->status);
    }

    public function test_collector_sees_message_on_not_resolved_report_and_reopen_clears_feedback_queue(): void
    {
        $report = Report::where('code', 'RPT-1001')->firstOrFail();
        $admin = $this->loginAs('admin@ecowatch.com');
        $admin->post("/cgso/reports/{$report->id}/approve")->assertSessionHasNoErrors();

        $resident = User::findOrFail($report->user_id);
        $this->actingAs($resident)->post("/resident/reports/{$report->id}/feedback", [
            'resolved' => 'no',
            'feedback_rating' => 2,
            'feedback_comment' => 'Still dirty near the corner',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Not Resolved', $report->fresh()->status);

        // Collector dashboard explains the Not Resolved status.
        $this->loginAs('collector@ecowatch.com')->get('/collector/dashboard')->assertSee('Resident reported this as Not Resolved.');

        // Reopening clears the unreviewed feedback count on CGSO dashboard.
        $admin = $this->loginAs('admin@ecowatch.com');
        $admin->post("/cgso/reports/{$report->id}/reopen", ['reopen_reason' => 'Trash still present on corner'])->assertSessionHasNoErrors();
        $admin->get('/cgso/dashboard')->assertViewHas('todoCounts', fn ($counts) => $counts['feedback'] === 0);
        $admin->get('/cgso/reports?feedback=not_resolved')->assertViewHas('reports', fn ($page) => $page->count() === 0);
    }

    public function test_reassigning_keeps_existing_past_target_date_but_rejects_new_past_date(): void
    {
        $report = Report::where('code', 'RPT-1003')->firstOrFail();
        $juan = User::where('email', 'collector@ecowatch.com')->firstOrFail();
        $pedro = User::where('email', 'pedro@ecowatch.com')->firstOrFail();
        $report->update([
            'status' => 'Assigned',
            'collector_id' => $juan->id,
            'target_date' => '2020-01-15',
        ]);

        $admin = $this->loginAs('admin@ecowatch.com');
        // Keeping the existing past target_date works.
        $admin->post("/cgso/reports/{$report->id}/assign", [
            'collector_id' => $pedro->id,
            'target_date' => '2020-01-15',
            'reason' => 'Closer collector',
        ])->assertSessionHasNoErrors();
        $this->assertSame($pedro->id, $report->fresh()->collector_id);

        // Entering a different past date still fails validation.
        $admin->post("/cgso/reports/{$report->id}/assign", [
            'collector_id' => $juan->id,
            'target_date' => '2020-01-10',
            'reason' => 'Another change',
        ])->assertSessionHasErrors('target_date');
    }

    public function test_schedule_conflict_guard_and_orphaned_schedule_toggle(): void
    {
        $this->assertNull(Schedule::findConflict(1, '08:00', null));
        $this->assertNull(Schedule::findConflict(null, '08:00', ['Mon']));

        $orphan = Schedule::create([
            'truck_id' => null,
            'barangay_id' => 1,
            'days' => ['Mon'],
            'pickup_time' => '09:00',
            'is_active' => false,
        ]);

        $this->loginAs('admin@ecowatch.com')->patch("/cgso/schedules/{$orphan->id}/toggle")->assertSessionHasErrors('truck_id');
        $this->assertFalse($orphan->fresh()->is_active);
    }

    public function test_multi_schedule_route_shows_active_when_second_schedule_is_active(): void
    {
        $route = TruckRoute::where('name', 'Route A')->firstOrFail();
        $firstSchedule = $route->schedules()->firstOrFail();
        $firstSchedule->update(['is_active' => false]);

        Schedule::create([
            'truck_id' => $route->truck_id,
            'barangay_id' => $route->barangay_id,
            'truck_route_id' => $route->id,
            'days' => ['Sat'],
            'pickup_time' => '10:00',
            'is_active' => true,
        ]);

        $response = $this->loginAs('admin@ecowatch.com')->get('/cgso/routes');
        $response->assertOk()->assertSee('Saturday, 10:00 AM')->assertSee('(+1 more)');
    }

    public function test_cgso_dashboard_ignores_orphaned_schedules_and_external_intended_url(): void
    {
        Carbon::setTestNow('2026-11-02 09:00:00'); // Monday
        $admin = $this->loginAs('admin@ecowatch.com');
        $countBefore = $admin->get('/cgso/dashboard')->viewData('stats')["Today's Collections"];

        Schedule::create([
            'truck_id' => null,
            'barangay_id' => 1,
            'days' => ['Mon'],
            'pickup_time' => '11:00',
            'is_active' => true,
        ]);

        $countAfter = $admin->get('/cgso/dashboard')->viewData('stats')["Today's Collections"];
        $this->assertSame($countBefore, $countAfter);

        // External intended URL is ignored on login.
        Auth::logout();
        $this->withSession(['url.intended' => 'https://evil.example.com/phish'])
            ->post('/login', ['email' => 'resident@ecowatch.com', 'password' => 'resident123'])
            ->assertRedirect('/resident/dashboard');
    }

    public function test_users_rename_modal_isolation_and_citizen_dashboard_open_link(): void
    {
        $admin = $this->loginAs('admin@ecowatch.com');
        $barangay = Barangay::where('name', 'San Juan')->firstOrFail();
        $otherBarangay = Barangay::where('name', 'Washington')->firstOrFail();

        // Rename barangay modal reopens on duplicate name error.
        $renameResp = $admin->followingRedirects()->from('/cgso/users')->put("/cgso/barangays/{$barangay->id}", [
            '_form' => 'b'.$barangay->id,
            'name' => $otherBarangay->name,
        ]);
        $this->assertMatchesRegularExpression('/id="renB'.$barangay->id.'".*?class="modal-bg\s+open\s*"|class="modal-bg\s+open\s*"\s+id="renB'.$barangay->id.'"/s', $renameResp->getContent());

        // Validation error on Create Official does not leak typed name into Create Collector modal.
        $officialResp = $admin->followingRedirects()->from('/cgso/users')->post('/cgso/officials', [
            '_form' => 'official',
            'barangay_id' => $barangay->id,
            'name' => 'LeakyOfficialName',
            'email' => 'invalid-email',
            'password' => 'Secret1234',
        ]);
        $officialResp->assertSee('id="official-name" name="name" value="LeakyOfficialName"', false);
        $officialResp->assertSee('id="collector-name" name="name" value=""', false);

        // Citizen dashboard View links include ?open=ID and /resident/reports?open=ID renders modal open.
        $report = Report::where('code', 'RPT-1001')->firstOrFail();
        $resident = $this->loginAs('resident@ecowatch.com');
        $resident->get('/resident/dashboard')->assertSee('?open='.$report->id, false);
        $modalResp = $resident->get('/resident/reports?open='.$report->id);
        $this->assertMatchesRegularExpression('/modal-bg\s+open/', $modalResp->getContent());
    }

    public function test_barangay_official_sees_barangay_badge_and_report_form_locks_barangay(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        $sanJuan = Barangay::where('name', 'San Juan')->firstOrFail();
        $washington = Barangay::where('name', 'Washington')->firstOrFail();
        $official = $this->loginAs('official.sanjuan@ecowatch.com');

        $dashboard = $official->get('/official/dashboard');
        $dashboard->assertOk();
        $dashboard->assertSee('role-chip-stacked');
        $dashboard->assertSee('<small>Barangay Official</small>', false);
        $dashboard->assertSee('<strong>San Juan</strong>', false);
        $dashboard->assertSee('Barangay San Juan');

        $reports = $official->get('/official/reports');
        $reports->assertOk();
        $reports->assertSee('role-chip-stacked');
        $reports->assertSee('<small>Barangay Official</small>', false);
        $reports->assertSee('<strong>San Juan</strong>', false);
        $reports->assertSee('Other reports in Barangay San Juan');

        $account = $official->get('/account');
        $account->assertOk();
        $account->assertSee('role-chip-stacked');
        $account->assertSee('<small>Barangay Official</small>', false);
        $account->assertSee('<strong>San Juan</strong>', false);
        $account->assertSee('Role: Barangay Official — Barangay San Juan');

        $create = $official->get('/official/reports/create');
        $create->assertOk();
        $create->assertSee('role-chip-stacked');
        $create->assertSee('<small>Barangay Official</small>', false);
        $create->assertSee('<strong>San Juan</strong>', false);
        $create->assertSee('name="barangay_id" value="'.$sanJuan->id.'"', false);
        $create->assertSee('Automatically set to your assigned barangay.');
        $create->assertDontSee('>Washington<', false);

        $badResp = $official->post('/official/reports', [
            'category' => Report::CATEGORIES[0],
            'barangay_id' => $washington->id,
            'location_text' => 'Washington Wharf',
            'description' => 'Wrong barangay test.',
            'photo' => UploadedFile::fake()->image('waste.jpg'),
            'lat' => 9.789,
            'lng' => 125.495,
            'submission_token' => (string) Str::uuid(),
        ]);
        $badResp->assertSessionHasErrors('barangay_id');

        $goodResp = $official->post('/official/reports', [
            'category' => Report::CATEGORIES[0],
            'barangay_id' => $sanJuan->id,
            'location_text' => 'Purok 2 Main Road',
            'description' => 'Overflowing street bin.',
            'photo' => UploadedFile::fake()->image('waste2.jpg'),
            'lat' => 9.789,
            'lng' => 125.495,
            'submission_token' => (string) Str::uuid(),
        ]);
        $goodResp->assertSessionHasNoErrors();
        $goodResp->assertRedirect(route('official.reports'));

        $created = Report::where('location_text', 'Purok 2 Main Road')->firstOrFail();
        $this->assertSame($sanJuan->id, $created->barangay_id);
    }

    public function test_cgso_can_view_weekly_monthly_and_yearly_summary_reports(): void
    {
        $barangay = Barangay::firstOrFail();
        $resident = User::where('role', 'resident')->firstOrFail();

        $weekReport = Report::create([
            'code' => 'RPT-WK01',
            'submission_token' => (string) Str::uuid(),
            'category' => Report::CATEGORIES[0],
            'barangay_id' => $barangay->id,
            'user_id' => $resident->id,
            'location_text' => 'This Week Street',
            'description' => 'Sample report this week.',
            'lat' => 9.788,
            'lng' => 125.495,
            'status' => 'Resolved',
            'photo_path' => 'img/sample-proof.png',
        ]);
        $weekReport->created_at = Carbon::parse('2026-06-15 09:00:00');
        $weekReport->save();

        $monthReport = Report::create([
            'code' => 'RPT-MO02',
            'submission_token' => (string) Str::uuid(),
            'category' => Report::CATEGORIES[1],
            'barangay_id' => $barangay->id,
            'user_id' => $resident->id,
            'location_text' => 'Earlier Month Street',
            'description' => 'Sample report earlier month.',
            'lat' => 9.788,
            'lng' => 125.495,
            'status' => 'Pending',
            'photo_path' => 'img/sample-proof.png',
        ]);
        $monthReport->created_at = Carbon::parse('2026-04-12 09:00:00');
        $monthReport->save();

        $lastYearReport = Report::create([
            'code' => 'RPT-YR03',
            'submission_token' => (string) Str::uuid(),
            'category' => Report::CATEGORIES[0],
            'barangay_id' => $barangay->id,
            'user_id' => $resident->id,
            'location_text' => 'Last Year Street',
            'description' => 'Sample report last year.',
            'lat' => 9.788,
            'lng' => 125.495,
            'status' => 'Resolved',
            'photo_path' => 'img/sample-proof.png',
        ]);
        $lastYearReport->created_at = Carbon::parse('2025-05-10 09:00:00');
        $lastYearReport->save();

        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00'));
        try {
            $admin = $this->loginAs('admin@ecowatch.com');

            $weekly = $admin->get('/cgso/dashboard?period=weekly');
            $weekly->assertOk();
            $weekly->assertSee('Weekly Report (');
            $weekly->assertSee('RPT-WK01');
            $weekly->assertDontSee('RPT-MO02');
            $weekly->assertDontSee('RPT-YR03');

            $monthly = $admin->get('/cgso/dashboard?period=monthly&month=2026-04');
            $monthly->assertOk();
            $monthly->assertSee('Monthly Report (April 2026)');
            $monthly->assertSee('RPT-MO02');
            $monthly->assertDontSee('RPT-WK01');

            $yearly = $admin->get('/cgso/dashboard?period=yearly&year=2025');
            $yearly->assertOk();
            $yearly->assertSee('Yearly Report (2025)');
            $yearly->assertSee('RPT-YR03');
            $yearly->assertDontSee('RPT-WK01');

            $listWeekly = $admin->get('/cgso/reports?period=weekly');
            $listWeekly->assertOk();
            $listWeekly->assertSee('RPT-WK01');
            $listWeekly->assertDontSee('RPT-MO02');

            $listYearly = $admin->get('/cgso/reports?period=yearly');
            $listYearly->assertOk();
            $listYearly->assertSee('RPT-WK01');
            $listYearly->assertSee('RPT-MO02');
            $listYearly->assertDontSee('RPT-YR03');
        } finally {
            Carbon::setTestNow();
        }
    }
}

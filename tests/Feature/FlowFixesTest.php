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
}

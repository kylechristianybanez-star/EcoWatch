<?php

namespace Tests\Feature;

use App\Models\CrewDailyDeployment;
use App\Models\Report;
use App\Models\Truck;
use App\Models\TruckCrewMember;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrewDeploymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function loginAs(string $email)
    {
        $user = User::where('email', $email)->firstOrFail();

        return $this->actingAs($user);
    }

    public function test_each_seeded_truck_has_five_crew_members_and_cgso_can_update_crew(): void
    {
        $truckOne = Truck::where('truck_code', 'TRUCK-001')->firstOrFail();
        $summary = $truckOne->todayCrewSummary();

        $this->assertSame(5, $summary['regular_count']);
        $this->assertSame(5, $summary['present_count']);
        $this->assertCount(4, $truckOne->crewMembers);

        $admin = $this->loginAs('admin@ecowatch.com');
        $admin->put("/cgso/trucks/{$truckOne->id}", [
            'truck_code' => $truckOne->truck_code,
            'plate_number' => $truckOne->plate_number,
            'capacity_tons' => $truckOne->capacity_tons,
            'collector_id' => $truckOne->collector_id,
            'crew_names' => ['Helper Alpha', 'Helper Beta', 'Helper Gamma', 'Helper Delta'],
        ])->assertSessionHasNoErrors();

        $names = $truckOne->fresh()->crewMembers()->pluck('name')->all();
        $this->assertSame(['Helper Alpha', 'Helper Beta', 'Helper Gamma', 'Helper Delta'], $names);
    }

    public function test_cgso_can_mark_absences_and_move_crew_to_cover_another_truck_for_today_only(): void
    {
        Carbon::setTestNow('2026-11-30 08:00:00');
        $admin = $this->loginAs('admin@ecowatch.com');

        $truckOne = Truck::where('truck_code', 'TRUCK-001')->firstOrFail();
        $truckTwo = Truck::where('truck_code', 'TRUCK-002')->firstOrFail();
        $truckOneHelpers = $truckOne->crewMembers()->get();
        $truckTwoHelpers = $truckTwo->crewMembers()->get();

        // Mark 3 helpers on Truck #01 Absent -> 2/5 present (driver + 1 helper).
        for ($i = 0; $i < 3; $i++) {
            $admin->post("/cgso/collections/crew/{$truckOneHelpers[$i]->id}", [
                'status' => 'Absent',
                'assigned_truck_id' => $truckOne->id,
            ])->assertSessionHasNoErrors();
        }

        // Move 2 present helpers from Truck #02 to cover Truck #01 -> Truck #01 becomes 4/5, Truck #02 becomes 3/5.
        for ($j = 0; $j < 2; $j++) {
            $admin->post("/cgso/collections/crew/{$truckTwoHelpers[$j]->id}", [
                'status' => 'Present',
                'assigned_truck_id' => $truckOne->id,
            ])->assertSessionHasNoErrors();
        }

        $summaryOne = $truckOne->fresh()->todayCrewSummary();
        $summaryTwo = $truckTwo->fresh()->todayCrewSummary();
        $this->assertSame(4, $summaryOne['present_count']);
        $this->assertSame(3, $summaryTwo['present_count']);

        $admin->get('/cgso/collections')
            ->assertOk()
            ->assertSee('4/5 present')
            ->assertSee('3/5 present')
            ->assertSee('Covering from Truck #02');

        $this->loginAs('collector@ecowatch.com')
            ->get('/collector/dashboard')
            ->assertOk()
            ->assertSee($truckTwoHelpers[0]->name)
            ->assertSee('Covering from Truck #02')
            ->assertSee('Absent today');

        // Tomorrow everyone automatically returns to their regular truck (5/5 present).
        Carbon::setTestNow('2026-12-01 08:00:00');
        $this->assertSame(5, $truckOne->fresh()->todayCrewSummary()['present_count']);
        $this->assertSame(5, $truckTwo->fresh()->todayCrewSummary()['present_count']);
    }

    public function test_crew_deployment_enforces_maintenance_and_role_guards(): void
    {
        $truckTwo = Truck::where('truck_code', 'TRUCK-002')->firstOrFail();
        $maintenanceTruck = Truck::where('truck_code', 'TRUCK-004')->firstOrFail();
        $helper = TruckCrewMember::where('truck_id', $truckTwo->id)->firstOrFail();

        $this->loginAs('resident@ecowatch.com')
            ->post("/cgso/collections/crew/{$helper->id}", ['status' => 'Absent'])
            ->assertForbidden();

        $this->loginAs('admin@ecowatch.com')
            ->post("/cgso/collections/crew/{$helper->id}", [
                'status' => 'Present',
                'assigned_truck_id' => $maintenanceTruck->id,
            ])
            ->assertSessionHasErrors('crew');

        // Marking a helper Absent clears any temporary assigned truck.
        $this->loginAs('admin@ecowatch.com')
            ->post("/cgso/collections/crew/{$helper->id}", [
                'status' => 'Absent',
                'assigned_truck_id' => $truckTwo->id,
            ])
            ->assertSessionHasNoErrors();

        $deployment = CrewDailyDeployment::where('truck_crew_member_id', $helper->id)->firstOrFail();
        $this->assertSame('Absent', $deployment->status);
        $this->assertNull($deployment->assigned_truck_id);
    }

    public function test_assigning_report_with_collector_automatically_links_available_truck(): void
    {
        $pending = Report::where('code', 'RPT-1003')->firstOrFail();
        $pedro = User::where('email', 'pedro@ecowatch.com')->with('truck')->firstOrFail();

        $this->loginAs('admin@ecowatch.com')
            ->post("/cgso/reports/{$pending->id}/assign", [
                'collector_id' => $pedro->id,
                'instructions' => 'Bring extra sacks',
            ])
            ->assertSessionHasNoErrors();

        $pending->refresh();
        $this->assertSame($pedro->id, $pending->collector_id);
        $this->assertSame($pedro->truck->id, $pending->assigned_truck_id);
    }

    public function test_backup_collector_can_operate_when_driver_phone_is_unavailable(): void
    {
        Carbon::setTestNow('2026-11-02 09:00:00'); // Monday: Truck #01 Route A is scheduled today

        $admin = $this->loginAs('admin@ecowatch.com');
        $truckOne = Truck::where('truck_code', 'TRUCK-001')->firstOrFail();
        $truckTwo = Truck::where('truck_code', 'TRUCK-002')->firstOrFail();

        $backup = User::create([
            'name' => 'Backup Ben',
            'email' => 'backup.ben@ecowatch.com',
            'password' => 'collector123',
            'role' => 'collector',
        ]);

        // Cannot assign same collector as both main driver and backup.
        $admin->put("/cgso/trucks/{$truckOne->id}", [
            'truck_code' => $truckOne->truck_code,
            'plate_number' => $truckOne->plate_number,
            'capacity_tons' => $truckOne->capacity_tons,
            'collector_id' => $truckOne->collector_id,
            'backup_collector_id' => $truckOne->collector_id,
        ])->assertSessionHasErrors('backup_collector_id');

        // Cannot assign main driver of Truck #02 as backup on a new truck either.
        $admin->post('/cgso/trucks', [
            'truck_code' => 'TRUCK-099',
            'plate_number' => 'TMP-99',
            'capacity_tons' => 5,
            'status' => 'Available',
            'collector_id' => $backup->id,
            'backup_collector_id' => $truckTwo->collector_id,
        ])->assertSessionHasErrors('backup_collector_id');

        // Assign Backup Ben to Truck #01.
        $admin->put("/cgso/trucks/{$truckOne->id}", [
            'truck_code' => $truckOne->truck_code,
            'plate_number' => $truckOne->plate_number,
            'capacity_tons' => $truckOne->capacity_tons,
            'collector_id' => $truckOne->collector_id,
            'backup_collector_id' => $backup->id,
        ])->assertSessionHasNoErrors();

        $report = Report::where('code', 'RPT-1003')->firstOrFail();
        $admin->post("/cgso/reports/{$report->id}/assign", [
            'collector_id' => $truckOne->collector_id,
        ])->assertSessionHasNoErrors();

        // Backup Ben logs in on his own phone and runs Truck #01's workflow.
        $backupSession = $this->actingAs($backup);
        $backupSession->get('/collector/dashboard')
            ->assertOk()
            ->assertSee('Backup Collector login active for Truck #01')
            ->assertSee('RPT-1003');

        $areaOne = $truckOne->routes()->firstOrFail()->areas()->firstOrFail();
        $backupSession->post("/collector/areas/{$areaOne->id}", ['status' => 'Collecting'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Collecting', $areaOne->fresh()->today_status);

        $backupSession->post('/collector/notes', [
            'truck_route_id' => $areaOne->truck_route_id,
            'note' => 'Driver phone lowbat; backup logging progress.',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('collection_notes', [
            'truck_id' => $truckOne->id,
            'user_id' => $backup->id,
            'note' => 'Driver phone lowbat; backup logging progress.',
        ]);

        // Backup Ben can start cleanup and submit evidence for Truck #01's report under his own audit ID.
        $backupSession->post("/collector/reports/{$report->id}/start")->assertSessionHasNoErrors();
        $this->assertSame('In Progress', $report->fresh()->status);

        $before = \Illuminate\Http\UploadedFile::fake()->image('before.jpg');
        $after = \Illuminate\Http\UploadedFile::fake()->image('after.jpg');
        $backupSession->post("/collector/reports/{$report->id}/evidence", [
            'before_photo' => $before,
            'after_photo' => $after,
            'remarks' => 'Cleaned via backup phone',
        ])->assertSessionHasNoErrors();

        $this->assertSame('For Verification', $report->fresh()->status);
        $this->assertDatabaseHas('report_reviews', [
            'report_id' => $report->id,
            'action' => 'Submitted',
            'user_id' => $backup->id,
        ]);

        // Backup Ben cannot touch Truck #02's area or reports assigned to Truck #02.
        $truckTwoArea = $truckTwo->routes()->firstOrFail()->areas()->firstOrFail();
        $backupSession->post("/collector/areas/{$truckTwoArea->id}", ['status' => 'Collecting'])
            ->assertForbidden();

        // Deactivating Backup Ben clears backup_collector_id on Truck #01.
        $this->loginAs('admin@ecowatch.com')
            ->patch("/cgso/users/{$backup->id}/deactivate")
            ->assertSessionHasNoErrors();
        $this->assertNull($truckOne->fresh()->backup_collector_id);
    }

    public function test_cgso_can_mark_all_crew_of_a_truck_present_in_one_click(): void
    {
        Carbon::setTestNow('2026-11-30 08:00:00');
        $admin = $this->loginAs('admin@ecowatch.com');

        $truckOne = Truck::where('truck_code', 'TRUCK-001')->firstOrFail();
        $truckTwo = Truck::where('truck_code', 'TRUCK-002')->firstOrFail();
        $maintenanceTruck = Truck::where('truck_code', 'TRUCK-004')->firstOrFail();
        $helpers = $truckOne->crewMembers()->get();

        // Mark 2 helpers Absent and move 1 helper to cover Truck #02 -> Truck #01 drops to 2/5 present.
        $admin->post("/cgso/collections/crew/{$helpers[0]->id}", ['status' => 'Absent']);
        $admin->post("/cgso/collections/crew/{$helpers[1]->id}", ['status' => 'Absent']);
        $admin->post("/cgso/collections/crew/{$helpers[2]->id}", [
            'status' => 'Present',
            'assigned_truck_id' => $truckTwo->id,
        ]);
        $this->assertSame(2, $truckOne->fresh()->todayCrewSummary()['present_count']);

        // 1-click "All Present" brings all 4 regular helpers back to Present on Truck #01.
        $admin->post("/cgso/collections/trucks/{$truckOne->id}/all-present")
            ->assertSessionHasNoErrors();
        $this->assertSame(5, $truckOne->fresh()->todayCrewSummary()['present_count']);

        // Maintenance truck cannot be marked all present, and non-CGSO roles get 403.
        $admin->post("/cgso/collections/trucks/{$maintenanceTruck->id}/all-present")
            ->assertSessionHasErrors('crew');
        $this->loginAs('resident@ecowatch.com')
            ->post("/cgso/collections/trucks/{$truckOne->id}/all-present")
            ->assertForbidden();
    }

    public function test_cgso_can_mark_driver_absent_and_activate_backup_or_flag_needs_driver(): void
    {
        Carbon::setTestNow('2026-11-30 08:00:00');
        $truckOne = Truck::where('truck_code', 'TRUCK-001')->firstOrFail();

        $backup = User::create([
            'name' => 'Backup Ben',
            'email' => 'backup.driver@ecowatch.com',
            'password' => 'collector123',
            'role' => 'collector',
        ]);

        // Non-CGSO users get 403.
        $this->loginAs('resident@ecowatch.com')
            ->post("/cgso/collections/trucks/{$truckOne->id}/driver-status", ['status' => 'Absent'])
            ->assertForbidden();

        // Mark driver Absent when there is no backup assigned -> 4/5 present + Needs driver.
        $admin = $this->loginAs('admin@ecowatch.com');
        $admin->post("/cgso/collections/trucks/{$truckOne->id}/driver-status", ['status' => 'Absent'])
            ->assertSessionHasNoErrors();

        $summary = $truckOne->fresh()->todayCrewSummary();
        $this->assertSame('Absent', $summary['driver_status']);
        $this->assertTrue($summary['needs_driver']);
        $this->assertSame(4, $summary['present_count']);

        $admin->get('/cgso/collections')
            ->assertOk()
            ->assertSee('Needs driver')
            ->assertSee('No backup assigned');

        // Assign a Backup Collector while the driver is Absent -> Backup drives today (5/5 present).
        $admin->put("/cgso/trucks/{$truckOne->id}", [
            'truck_code' => $truckOne->truck_code,
            'plate_number' => $truckOne->plate_number,
            'capacity_tons' => $truckOne->capacity_tons,
            'collector_id' => $truckOne->collector_id,
            'backup_collector_id' => $backup->id,
        ])->assertSessionHasNoErrors();

        $summaryWithBackup = $truckOne->fresh()->todayCrewSummary();
        $this->assertTrue($summaryWithBackup['backup_active']);
        $this->assertFalse($summaryWithBackup['needs_driver']);
        $this->assertSame(5, $summaryWithBackup['present_count']);

        $admin->get('/cgso/collections')
            ->assertOk()
            ->assertSee('Backup driving: Backup Ben');

        $this->actingAs($backup)
            ->get('/collector/dashboard')
            ->assertOk()
            ->assertSee('Absent today')
            ->assertSee('Driving today (Backup)');

        // All Present resets driver back to Present as well.
        $this->loginAs('admin@ecowatch.com')
            ->post("/cgso/collections/trucks/{$truckOne->id}/all-present")
            ->assertSessionHasNoErrors();
        $this->assertSame('Present', $truckOne->fresh()->todayCrewSummary()['driver_status']);

        // Tomorrow resets driver attendance automatically even if marked Absent today.
        $this->loginAs('admin@ecowatch.com')
            ->post("/cgso/collections/trucks/{$truckOne->id}/driver-status", ['status' => 'Absent'])
            ->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-12-01 08:00:00');
        $this->assertSame('Present', $truckOne->fresh()->todayCrewSummary()['driver_status']);
    }
}

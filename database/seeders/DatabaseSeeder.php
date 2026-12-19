<?php

namespace Database\Seeders;

use App\Models\Announcement;
use App\Models\Barangay;
use App\Models\Report;
use App\Models\ReportAssignment;
use App\Models\ReportReview;
use App\Models\Schedule;
use App\Models\Truck;
use App\Models\TruckCrewMember;
use App\Models\TruckRoute;
use App\Models\User;
use Illuminate\Database\Seeder;

/** Realistic Surigao City demo data for EcoWatch. Safe to run more than once. */
class DatabaseSeeder extends Seeder
{
    /** Creates the user if the email does not exist yet. */
    private function makeUser(
        string $email,
        string $name,
        string $role,
        string $password,
        ?Barangay $barangay = null,
        ?string $phone = null
    ) {
        $barangayId = null;
        if ($barangay) {
            $barangayId = $barangay->id;
        }

        return User::firstOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'role' => $role,
                'password' => $password,
                'barangay_id' => $barangayId,
                'phone' => $phone,
            ]
        );
    }

    public function run(): void
    {
        $barangays = [];
        $barangayNames = [
            'San Juan',
            'Washington',
            'Luna',
            'Taft',
            'Rizal',
            'Bonifacio',
            'Ipil',
            'Alang-alang',
            'Anomar',
            'Lipata',
        ];
        foreach ($barangayNames as $name) {
            $barangays[$name] = Barangay::firstOrCreate(['name' => $name]);
        }

        // ---- Core Users (preserve initial IDs 1..8) ----
        $admin = $this->makeUser('admin@ecowatch.com', 'City Admin', 'cgso', 'admin123', null, '0917-100-0001');
        $maria = $this->makeUser('resident@ecowatch.com', 'Maria Clara', 'resident', 'resident123', $barangays['San Juan'], '0917-200-0101');
        $roberto = $this->makeUser('official.sanjuan@ecowatch.com', 'Roberto Cruz', 'official', 'official123', $barangays['San Juan'], '0917-300-0101');
        $collectors = [
            1 => $this->makeUser('collector@ecowatch.com', 'Juan Dela Cruz', 'collector', 'collector123', null, '0917-400-0001'),
            2 => $this->makeUser('pedro@ecowatch.com', 'Pedro Santos', 'collector', 'collector123', null, '0917-400-0002'),
            3 => $this->makeUser('mario@ecowatch.com', 'Mario Reyes', 'collector', 'collector123', null, '0917-400-0003'),
            4 => $this->makeUser('ana@ecowatch.com', 'Ana Villanueva', 'collector', 'collector123', null, '0917-400-0004'),
            5 => $this->makeUser('carlo@ecowatch.com', 'Carlo Ramos', 'collector', 'collector123', null, '0917-400-0005'),
        ];

        // ---- Additional Barangay Officials, Residents, & Backup Collector ----
        $elenaOfficial = $this->makeUser('official.washington@ecowatch.com', 'Elena Reyes', 'official', 'official123', $barangays['Washington'], '0917-300-0102');
        $marcoOfficial = $this->makeUser('official.taft@ecowatch.com', 'Marco Villanueva', 'official', 'official123', $barangays['Taft'], '0917-300-0103');
        $liza = $this->makeUser('resident.washington@ecowatch.com', 'Liza Mendoza', 'resident', 'resident123', $barangays['Washington'], '0917-200-0102');
        $jose = $this->makeUser('resident.taft@ecowatch.com', 'Jose Bautista', 'resident', 'resident123', $barangays['Taft'], '0917-200-0103');
        $backupTwo = $this->makeUser('backup2@ecowatch.com', 'Arnel Torres', 'collector', 'collector123', null, '0917-400-0006');

        // ---- Trucks ----
        // Every record is looked up first, so running the seeder again never duplicates or overwrites anything.
        $truckInfo = [
            1 => ['ABC-1234', 10, 'On Route', '#2F9E44', null],
            2 => ['DEF-5678', 8, 'On Route', '#1971C2', $backupTwo->id],
            3 => ['GHI-9012', 10, 'Available', '#E8590C', null],
            4 => ['JKL-3456', 6, 'Maintenance', '#9C36B5', null],
            5 => ['MNO-7890', 10, 'Available', '#E03131', null],
        ];
        $trucks = [];
        foreach ($truckInfo as $number => $info) {
            $code = 'TRUCK-00'.$number;
            $truck = Truck::where('truck_code', $code)->first();
            if (! $truck) {
                $plate = $info[0];
                if (Truck::where('plate_number', $plate)->exists()) {
                    $plate = 'DEMO-'.$number.'00'.$number;
                }
                $collectorId = $collectors[$number]->id;
                if (Truck::where('collector_id', $collectorId)->exists()) {
                    $collectorId = null;
                }
                $backupCollectorId = $info[4];
                if ($backupCollectorId && (
                    Truck::where('collector_id', $backupCollectorId)->exists()
                    || Truck::where('backup_collector_id', $backupCollectorId)->exists()
                )) {
                    $backupCollectorId = null;
                }
                $truck = Truck::create([
                    'truck_code' => $code,
                    'plate_number' => $plate,
                    'capacity_tons' => $info[1],
                    'status' => $info[2],
                    'color' => $info[3],
                    'collector_id' => $collectorId,
                    'backup_collector_id' => $backupCollectorId,
                ]);
            }
            $trucks[$number] = $truck;
        }

        // ---- Regular 5-person crew per truck (1 driver/lead + 4 collector helpers) ----
        $defaultCrews = [
            1 => ['Rico Cruz', 'Mark Dizon', 'Noel Mendoza', 'Leo Bautista'],
            2 => ['Arnel Torres', 'Dino Lopez', 'Ben Navarro', 'Joel Villanueva'],
            3 => ['Dennis Navarro', 'Gerry Ramos', 'Bong Castro', 'Toto Aquino'],
            4 => ['Eric Morales', 'Paolo Garcia', 'Jun Perez', 'Nilo Fernandez'],
            5 => ['Alex Lim', 'Ramon Flores', 'Rey Castillo', 'Sam Mercado'],
        ];
        foreach ($defaultCrews as $number => $memberNames) {
            if (! isset($trucks[$number])) {
                continue;
            }
            $truck = $trucks[$number];
            if ($truck->crewMembers()->count() > 0) {
                continue;
            }
            foreach ($memberNames as $memberName) {
                TruckCrewMember::create([
                    'truck_id' => $truck->id,
                    'name' => $memberName,
                    'is_active' => true,
                ]);
            }
        }

        // ---- Routes and their schedules (one exact pickup time each) ----
        // [truck, route name, barangay, path, streets, days, pickup time]
        $routes = [
            [1, 'Route A', 'San Juan', [[9.7915, 125.4890], [9.7898, 125.4905], [9.7885, 125.4918]], ['Washington Street', 'Rizal Street', 'Borromeo Street', 'Luna Street'], ['Mon', 'Wed', 'Fri'], '08:00'],
            [2, 'Route B', 'Washington', [[9.7925, 125.4960], [9.7910, 125.4945], [9.7895, 125.4935]], ['Burgos Street', 'Narciso Street', 'San Nicolas Street'], ['Tue', 'Thu'], '07:00'],
            [3, 'Route C', 'Luna', [[9.7870, 125.4985], [9.7860, 125.4970], [9.7850, 125.4955]], ['Luna Street', 'Magsaysay Street', 'Roxas Street'], ['Wed'], '08:00'],
            [4, 'Route D', 'Taft', [[9.7935, 125.4920], [9.7928, 125.4930], [9.7920, 125.4940]], ['Taft Avenue', 'Bilang-Bilang Street', 'Diez Street'], ['Thu'], '13:00'],
            [5, 'Route E', 'Rizal', [[9.7840, 125.4900], [9.7855, 125.4915], [9.7865, 125.4930]], ['Del Pilar Street', 'Bonifacio Street', 'Magallanes Street'], ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'], '07:00'],
        ];
        foreach ($routes as $row) {
            $truckNumber = $row[0];
            $route = TruckRoute::where('truck_id', $trucks[$truckNumber]->id)->where('name', $row[1])->first();
            if (! $route) {
                $route = TruckRoute::create([
                    'truck_id' => $trucks[$truckNumber]->id,
                    'barangay_id' => $barangays[$row[2]]->id,
                    'name' => $row[1],
                    'path' => $row[3],
                ]);
                foreach ($row[4] as $position => $streetName) {
                    $route->areas()->create(['name' => $streetName, 'sort' => $position]);
                }
            }
            if (! Schedule::where('truck_route_id', $route->id)->exists()) {
                $isActive = true;
                if ($truckNumber === 4) {
                    $isActive = false; // Truck #04 is under maintenance
                }
                Schedule::create([
                    'truck_id' => $trucks[$truckNumber]->id,
                    'barangay_id' => $barangays[$row[2]]->id,
                    'truck_route_id' => $route->id,
                    'days' => $row[5],
                    'pickup_time' => $row[6],
                    'is_active' => $isActive,
                ]);
            }
        }
        $extraSchedules = [
            [1, 'Anomar', ['Sat'], '07:00'],
            [3, 'Ipil', ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'], '15:00'],
        ];
        foreach ($extraSchedules as $row) {
            $alreadyThere = Schedule::where('truck_id', $trucks[$row[0]]->id)
                ->where('barangay_id', $barangays[$row[1]]->id)
                ->exists();
            if (! $alreadyThere) {
                Schedule::create([
                    'truck_id' => $trucks[$row[0]]->id,
                    'barangay_id' => $barangays[$row[1]]->id,
                    'days' => $row[2],
                    'pickup_time' => $row[3],
                    'is_active' => true,
                ]);
            }
        }

        // ---- Announcements (dated relative to today) ----
        $today = now();
        $announcements = [
            [
                'Schedule Change',
                'Early Morning Collection Reminder',
                'Residents in San Juan and Washington are reminded to bring out tied waste sacks before 7:00 AM on scheduled pickup days.',
                $today->copy()->subDays(1)->toDateString(),
            ],
            [
                'Truck Maintenance',
                'Truck #04 Under Maintenance',
                'Truck #04 (JKL-3456) is temporarily under maintenance. Route D (Barangay Taft) collections may be delayed until repairs finish.',
                $today->copy()->subDays(3)->toDateString(),
            ],
            [
                'Cleanup Drive',
                'Surigao City Coastal Cleanup Drive',
                'Join the weekend community coastal cleanup drive near Lipata Port at 6:00 AM. Gloves and sacks will be provided.',
                $today->copy()->subDays(6)->toDateString(),
            ],
        ];
        foreach ($announcements as $row) {
            Announcement::firstOrCreate(
                ['title' => $row[1]],
                ['category' => $row[0], 'body' => $row[2], 'published_on' => $row[3]]
            );
        }

        // ---- Realistic Sample Reports across statuses and time periods ----
        // Preserve test invariants:
        // - RPT-1001..1004 keep exact barangays, reporters, and statuses.
        // - RPT-1004 keeps no before/after review record (used by legacy test cases).
        // - RPT-1005..1007 are Closed reports across Weekly, Monthly, and Yearly ranges.
        $statusMessages = [
            'Pending' => 'Report submitted.',
            'Assigned' => 'Assigned to a collector.',
            'In Progress' => 'Collector started the cleanup.',
            'For Verification' => 'Cleanup submitted. Waiting for the CGSO Administrator to verify.',
            'Resolved' => 'Cleanup approved by the CGSO Administrator.',
            'Closed' => 'Resident confirmed the cleanup is complete.',
        ];
        $statusOrder = ['Pending', 'Assigned', 'In Progress', 'For Verification', 'Resolved', 'Closed'];

        $thisWeekDate = $today->copy()->subDays(2);
        $lastMonthDate = $today->copy()->subMonthNoOverflow()->startOfMonth()->addDays(10);
        $earlierThisYearDate = $today->copy()->subMonthsNoOverflow(3)->startOfMonth()->addDays(12);

        $reports = [
            [
                'category' => 'Overflowing Garbage',
                'barangay' => 'San Juan',
                'reporter' => $maria,
                'location' => 'Near Washington St. corner, San Juan',
                'description' => 'Garbage bin overflowing for 3 days, attracting flies.',
                'lat' => 9.7905,
                'lng' => 125.4905,
                'status' => 'For Verification',
                'date' => $thisWeekDate,
                'truck' => 1,
                'collector' => 1,
                'photo' => 'img/sample-proof.png',
                'has_cleanup_photos' => true,
            ],
            [
                'category' => 'Illegal Dumping',
                'barangay' => 'Luna',
                'reporter' => $maria,
                'location' => 'Vacant lot beside Luna St., Barangay Luna',
                'description' => 'Someone dumped waste sacks and cardboard boxes beside the concrete fence.',
                'lat' => 9.7862,
                'lng' => 125.4972,
                'status' => 'In Progress',
                'date' => $today->copy()->subDay(),
                'truck' => 3,
                'collector' => 3,
                'photo' => 'img/sample-dumping.jpg',
                'has_cleanup_photos' => false,
            ],
            [
                'category' => 'Missed Collection',
                'barangay' => 'San Juan',
                'reporter' => $roberto,
                'location' => 'Rizal Street, San Juan',
                'description' => 'Tied garbage sacks along Rizal Street were left uncollected after morning pickup.',
                'lat' => 9.7893,
                'lng' => 125.4912,
                'status' => 'Pending',
                'date' => $today->copy(),
                'truck' => null,
                'collector' => null,
                'photo' => 'img/sample-sacks.jpg',
                'has_cleanup_photos' => false,
            ],
            [
                'category' => 'Uncollected Garbage',
                'barangay' => 'Rizal',
                'reporter' => $maria,
                'location' => 'Del Pilar Street, Rizal',
                'description' => 'Sacks left on the roadside after collection.',
                'lat' => 9.7850,
                'lng' => 125.4918,
                'status' => 'Resolved',
                'date' => $today->copy()->subDays(3),
                'truck' => 5,
                'collector' => 5,
                'photo' => 'img/sample-sacks.jpg',
                'has_cleanup_photos' => false,
            ],
            [
                'category' => 'Overflowing Garbage',
                'barangay' => 'Washington',
                'reporter' => $liza,
                'location' => 'Burgos Street corner Narciso St., Washington',
                'description' => 'Corner sidewalk bin overflowed with black garbage bags over the weekend.',
                'lat' => 9.7916,
                'lng' => 125.4952,
                'status' => 'Closed',
                'date' => $thisWeekDate,
                'truck' => 2,
                'collector' => 2,
                'photo' => 'img/sample-proof.png',
                'has_cleanup_photos' => true,
                'rating' => 5,
                'comment' => 'Very fast pickup and the sidewalk corner was swept clean.',
            ],
            [
                'category' => 'Illegal Dumping',
                'barangay' => 'Taft',
                'reporter' => $jose,
                'location' => 'Bilang-Bilang Port Road, Barangay Taft',
                'description' => 'Dumped waste sacks and boxes piled beside a vacant lot fence.',
                'lat' => 9.7931,
                'lng' => 125.4926,
                'status' => 'Closed',
                'date' => $lastMonthDate,
                'truck' => 3,
                'collector' => 3,
                'photo' => 'img/sample-dumping.jpg',
                'has_cleanup_photos' => true,
                'rating' => 4,
                'comment' => 'All dumped waste sacks were removed cleanly.',
            ],
            [
                'category' => 'Uncollected Garbage',
                'barangay' => 'Ipil',
                'reporter' => $liza,
                'location' => 'National Highway curb, Barangay Ipil',
                'description' => 'Several garbage sacks lined up along the residential curb needed pickup.',
                'lat' => 9.7825,
                'lng' => 125.4620,
                'status' => 'Closed',
                'date' => $earlierThisYearDate,
                'truck' => 5,
                'collector' => 5,
                'photo' => 'img/sample-sacks.jpg',
                'has_cleanup_photos' => true,
                'rating' => 5,
                'comment' => 'Thank you to the crew for clearing the roadside quickly.',
            ],
        ];

        foreach ($reports as $index => $row) {
            $token = 'demo-seed-report-'.($index + 1);
            if (Report::where('submission_token', $token)->exists()) {
                continue;
            }

            $codeNumber = 1001 + $index;
            while (Report::where('code', 'RPT-'.$codeNumber)->exists()) {
                $codeNumber++;
            }

            $status = $row['status'];
            $createdAt = $row['date']->copy();
            $truckId = null;
            if ($row['truck']) {
                $truckId = $trucks[$row['truck']]->id;
            }
            $collectorId = null;
            if ($row['collector']) {
                $collectorId = $collectors[$row['collector']]->id;
            }

            $assignedAt = null;
            if ($collectorId) {
                $assignedAt = $createdAt->copy()->addHours(2);
            }
            $startedAt = null;
            if (in_array($status, ['In Progress', 'For Verification', 'Resolved', 'Closed'], true)) {
                $startedAt = $createdAt->copy()->addHours(3);
            }

            $hasPhotos = $row['has_cleanup_photos'];
            $beforePhoto = null;
            $afterPhoto = null;
            $submittedAt = null;
            if ($hasPhotos) {
                $beforePhoto = 'img/sample-before.jpg';
                $afterPhoto = 'img/sample-after.jpg';
                $submittedAt = $createdAt->copy()->addHours(5);
            }

            $verifiedBy = null;
            $verifiedAt = null;
            if (in_array($status, ['Resolved', 'Closed'], true)) {
                $verifiedBy = $admin->id;
                $verifiedAt = $createdAt->copy()->addHours(7);
            }

            $feedback = null;
            $feedbackRating = null;
            $feedbackComment = null;
            $feedbackAt = null;
            if ($status === 'Closed') {
                $feedback = 'Resolved';
                $feedbackRating = $row['rating'] ?? null;
                $feedbackComment = $row['comment'] ?? null;
                $feedbackAt = $createdAt->copy()->addHours(9);
            }

            $report = Report::create([
                'code' => 'RPT-'.$codeNumber,
                'submission_token' => $token,
                'category' => $row['category'],
                'barangay_id' => $barangays[$row['barangay']]->id,
                'user_id' => $row['reporter']->id,
                'location_text' => $row['location'],
                'description' => $row['description'],
                'lat' => $row['lat'],
                'lng' => $row['lng'],
                'status' => $status,
                'assigned_truck_id' => $truckId,
                'collector_id' => $collectorId,
                'assigned_at' => $assignedAt,
                'started_at' => $startedAt,
                'photo_path' => $row['photo'],
                'before_photo' => $beforePhoto,
                'after_photo' => $afterPhoto,
                'submitted_at' => $submittedAt,
                'verified_by' => $verifiedBy,
                'verified_at' => $verifiedAt,
                'resident_feedback' => $feedback,
                'feedback_rating' => $feedbackRating,
                'feedback_comment' => $feedbackComment,
                'feedback_at' => $feedbackAt,
            ]);

            $report->timestamps = false;
            $report->created_at = $createdAt;
            $report->updated_at = $createdAt;
            $report->save();

            // Timeline: one line for every step up to the current status.
            foreach ($statusOrder as $step) {
                $report->logs()->create([
                    'status' => $step,
                    'message' => $statusMessages[$step],
                    'logged_on' => $createdAt->toDateString(),
                ]);
                if ($step === $status) {
                    break;
                }
            }

            if ($collectorId) {
                ReportAssignment::create([
                    'report_id' => $report->id,
                    'collector_id' => $collectorId,
                    'truck_id' => $truckId,
                    'assigned_by' => $admin->id,
                ]);
            }
            if ($hasPhotos) {
                $submittedReview = ReportReview::create([
                    'report_id' => $report->id,
                    'action' => 'Submitted',
                    'user_id' => $collectorId,
                    'before_photo' => 'img/sample-before.jpg',
                    'after_photo' => 'img/sample-after.jpg',
                ]);
                if ($status === 'Closed') {
                    $report->timestamps = false;
                    $report->feedback_review_id = $submittedReview->id;
                    $report->save();
                }
                if (in_array($status, ['Resolved', 'Closed'], true)) {
                    ReportReview::create([
                        'report_id' => $report->id,
                        'action' => 'Approved',
                        'user_id' => $admin->id,
                        'remarks' => 'Verified clean against before and after proof.',
                    ]);
                }
            }
        }
    }
}

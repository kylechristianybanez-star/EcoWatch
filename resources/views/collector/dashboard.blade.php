@extends('layouts.app')

@section('title', 'Collector')

@section('content')
  <div class="container">
    <h1>Hi, {{ auth()->user()->name }}</h1>
    <p class="subtitle">
      Here is your assigned truck, your collection routes and the reports assigned to you.
    </p>

    @include('partials.flash')

    @if(! $truck)
      <div class="card empty">No truck is assigned to you yet. Please contact the CGSO.</div>
    @else
      @if($truck->status === 'Maintenance')
        <div class="notice-box">
          <b>{{ $truck->label }} is under maintenance.</b>
          Collection progress updates are disabled until the CGSO sets the truck to Available.
        </div>
      @endif

      @if($isBackupCollector)
        <div class="notice-box">
          <b>Backup Collector login active for {{ $truck->label }}.</b>
          You can update route progress, send notes, and upload cleanup photos for this truck while
          the main driver's phone is unavailable. Your actions are recorded under your account.
        </div>
      @endif

      @if($isMainDriverAbsent)
        <div class="notice-box">
          <b>You are marked Absent for today on {{ $truck->label }}.</b>
          Contact the CGSO if this is a mistake — your backup collector can handle today's route.
        </div>
      @endif

      <div class="grid grid-two align-start">
        <div class="grid">
          <div class="card">
            <div class="collector-truck-header">
              <div class="collector-truck-title">
                <h3>🚚 My Truck</h3>
                <span class="pill">
                  <i class="dot" data-color="{{ $truck->color }}"></i>
                  {{ $truck->label }}
                </span>
              </div>
              <span class="badge {{ $truck->badge_class }}">{{ $truck->status }}</span>
            </div>

            <div class="collector-meta-strip">
              <div class="collector-meta-item">
                <small>Plate Number</small>
                <b>{{ $truck->plate_number }}</b>
              </div>
              <div class="collector-meta-item">
                <small>Truck Code</small>
                <b>{{ $truck->truck_code }}</b>
              </div>
              <div class="collector-meta-item">
                <small>Capacity</small>
                <b>{{ $truck->capacity_tons }} tons</b>
              </div>
            </div>

            <div class="collector-section">
              <div class="collector-section-head">
                <b>👥 Today's Crew</b>
                <span
                  @if($crewSummary['needs_cover'])
                    class="badge badge-Maintenance"
                  @else
                    class="badge badge-Active"
                  @endif
                >
                  {{ $crewSummary['present_count'] }}/{{ $crewSummary['regular_count'] }} present
                </span>
              </div>

              @if($crewSummary['driver_status'] === 'Absent' && $crewSummary['driver_name'])
                <div class="collector-driver-row collector-driver-absent">
                  <span>{{ $crewSummary['driver_name'] }} (Driver / Lead)</span>
                  <span class="badge badge-Reopened">Absent today</span>
                </div>
              @else
                <div class="collector-driver-row">
                  <span>
                    <b>{{ $crewSummary['driver_name'] ?? 'No driver assigned' }}</b>
                  </span>
                  <small class="subtitle">Driver / Lead</small>
                </div>
              @endif

              @if($crewSummary['backup_driver_name'])
                <div class="collector-driver-row">
                  @if($crewSummary['backup_active'])
                    <b>{{ $crewSummary['backup_driver_name'] }}</b>
                    <span class="badge badge-OnRoute">Driving today (Backup)</span>
                  @else
                    <span>{{ $crewSummary['backup_driver_name'] }}</span>
                    <small class="subtitle">Backup Login</small>
                  @endif
                </div>
              @endif

              <div class="collector-crew-grid">
                @foreach($crewSummary['present_helpers'] as $helper)
                  <div class="collector-crew-item">
                    <span class="collector-crew-dot"></span>
                    <span>{{ $helper['name'] }}</span>
                    @if($helper['is_covering'])
                      <span class="badge badge-OnRoute">Covering from {{ $helper['from_truck'] }}</span>
                    @endif
                  </div>
                @endforeach

                @foreach($crewSummary['moved_out_helpers'] as $movedOut)
                  <div class="collector-crew-item collector-crew-item-muted">
                    <span>{{ $movedOut['name'] }} — Covering {{ $movedOut['to_truck'] }} today</span>
                  </div>
                @endforeach

                @foreach($crewSummary['absent_helpers'] as $absentName)
                  <div class="collector-crew-item collector-crew-item-muted">
                    <span>{{ $absentName }} — Absent today</span>
                  </div>
                @endforeach
              </div>
            </div>

            <div class="collector-section">
              <div class="collector-section-head">
                <b>📅 My Schedules</b>
              </div>
              @if($schedules->count() > 0)
                <div class="collector-schedule-list">
                  @foreach($schedules as $schedule)
                    <div class="collector-schedule-item">
                      <div>
                        <b>{{ $schedule->barangay_name }}</b>
                        <div class="table-subtext">
                          {{ $schedule->days_label }} · {{ $schedule->pickup_time_label }}
                        </div>
                      </div>
                      @if($schedule->runsToday())
                        <span class="badge badge-Active">Today</span>
                      @endif
                    </div>
                  @endforeach
                </div>
              @else
                <div class="collector-empty-box">No active schedules.</div>
              @endif
            </div>
          </div>

          <div class="card">
            <h3>☰ Collection Progress</h3>
            @if($allRoutes->count() > 1)
              <p class="subtitle no-top-margin">Choose a route:</p>
            @endif

            <div class="route-picker">
              @foreach($allRoutes as $oneRoute)
                <a
                  href="{{ route('collector.dashboard', ['route' => $oneRoute->id]) }}"
                  @if($route && $route->id === $oneRoute->id)
                    class="current" aria-current="page"
                  @endif
                >
                  {{ $oneRoute->name }} ({{ $oneRoute->barangay_name }})
                  @if(in_array($oneRoute->id, $todayRouteIds))
                    · Today
                  @else
                    · Not today
                  @endif
                </a>
              @endforeach
            </div>

            @if($route)
              @if($routeIsToday)
                <p class="subtitle no-top-margin">
                  <b>{{ $route->name }}</b> is scheduled today. Change an area from Pending to
                  Collecting, then to Done.
                </p>
              @else
                <div class="notice-box">
                  <b>{{ $route->name }}</b> is not scheduled today. You can view its streets,
                  but progress can only be changed on its collection days.
                </div>
              @endif

              @forelse($route->areas as $area)
                <div class="area-row">
                  <span>
                    @if($area->today_status === 'Done')
                      ✅
                    @elseif($area->today_status === 'Collecting')
                      🟡
                    @else
                      ⚪
                    @endif
                    {{ $area->name }}
                  </span>

                  <form
                    method="POST"
                    action="{{ route('collector.areas.update', $area) }}"
                    class="toggle-group"
                  >
                    @csrf
                    @foreach(\App\Models\CollectionArea::STATUSES as $status)
                      @php
                        $buttonDisabled = ! $routeIsToday
                            || $truck->status === 'Maintenance'
                            || ! $area->canChangeTo($status);
                      @endphp
                      <button
                        name="status"
                        value="{{ $status }}"
                        @if($area->today_status === $status)
                          class="on-{{ $status }}"
                        @endif
                        @if($buttonDisabled)
                          disabled
                        @endif
                      >
                        {{ $status }}
                      </button>
                    @endforeach
                  </form>
                </div>
              @empty
                <p class="subtitle">No streets/areas have been added to this route yet.</p>
              @endforelse

              @if($areaCount > 0)
                <div class="progress"><i data-width="{{ $progressPercent }}"></i></div>
                <small class="subtitle">{{ $doneCount }} of {{ $areaCount }} areas completed</small>
              @endif
            @else
              <p class="subtitle">No route has been set for your truck yet.</p>
            @endif
          </div>
        </div>

        <div class="grid">
          <div class="card">
            <h3>🗺 Route Map</h3>
            <p class="subtitle no-top-margin">Your assigned collection route.</p>
            <div id="map" class="map small"></div>
          </div>

          <div class="card">
            <h3>📝 Add Collection Note</h3>
            <p class="subtitle no-top-margin">
              Enter an update or problem encountered during collection.
            </p>

            <form
              method="POST"
              action="{{ route('collector.notes.store') }}"
              enctype="multipart/form-data"
            >
              @csrf
              @php
                $selectedRouteId = 0;
                if ($route) {
                    $selectedRouteId = $route->id;
                }
              @endphp

              @if($allRoutes->count() > 0)
                <div class="field">
                  <label for="note-route">Route</label>
                  <select id="note-route" name="truck_route_id" required>
                    @foreach($allRoutes as $oneRoute)
                      <option
                        value="{{ $oneRoute->id }}"
                        @selected(old_text('truck_route_id', $selectedRouteId) == $oneRoute->id)
                      >
                        {{ $oneRoute->name }} ({{ $oneRoute->barangay_name }})
                      </option>
                    @endforeach
                  </select>
                </div>
              @endif

              <div class="button-row">
                <input
                  type="text"
                  name="note"
                  value="{{ old_text('note') }}"
                  maxlength="255"
                  aria-label="Collection note"
                  placeholder="e.g. Blocked road, delayed by 30 mins"
                  required
                >
                <button class="button primary" type="submit">Send Note</button>
              </div>

              <input
                type="file"
                name="photo"
                accept="image/jpeg,image/png,image/webp"
                aria-label="Optional note photo"
                class="file-input-top"
              >
              <small class="subtitle">Optional: attach a photo (JPG, PNG or WEBP, up to 5 MB).</small>
            </form>

            <div class="note-list">
              @forelse($notes as $note)
                <div class="note-item">
                  {{ $note->note }}
                  <span class="subtitle">
                    · {{ $note->created_at->format('Y-m-d g:i A') }}
                    @if($note->route_text)
                      · {{ $note->route_text }}
                    @endif
                  </span>
                  @if($note->photo_path)
                    <a class="photo-link" href="{{ asset($note->photo_path) }}">Photo</a>
                  @endif
                </div>
              @empty
                <p class="subtitle">No notes yet.</p>
              @endforelse
            </div>

            {{ $notes->links() }}
          </div>
        </div>
      </div>
    @endif

    <br>

    <div class="card">
      <h3>⚑ My Assigned Reports</h3>
      @forelse($activeReports as $report)
        @include('collector.report-card')
      @empty
        <p class="subtitle">No open reports are assigned to you.</p>
      @endforelse

      @if($finishedReports->count() > 0)
        <hr class="divider">
        <h3>Finished reports</h3>
        <div class="collector-finished-list">
          @foreach($finishedReports as $report)
            @php
              $approvalNote = null;
              if ($report->latestApproval && $report->latestApproval->remarks) {
                  $approvalNote = $report->latestApproval->remarks;
              }
            @endphp
            <div class="collector-finished-item">
              <div class="collector-finished-head">
                <div>
                  <b>{{ $report->code }} — {{ $report->category }}</b>
                  <div class="table-subtext">
                    @if($report->barangay)
                      {{ $report->barangay->name }} ·
                    @endif
                    {{ $report->location_text }}
                  </div>
                </div>
                <span class="badge {{ $report->badge_class }}">{{ $report->status }}</span>
              </div>

              <div class="table-subtext">The CGSO Administrator approved this cleanup.</div>

              @if($approvalNote)
                <div class="collector-cgso-note">
                  <b>📋 CGSO Note:</b> "{{ $approvalNote }}"
                </div>
              @endif

              @if($report->current_rating || $report->current_comment)
                <div class="collector-resident-feedback">
                  @if($report->current_rating)
                    <span class="cgso-feedback-rating">
                      <span class="star-display">{{ $report->starsText() }}</span>
                      <b>{{ $report->current_rating }}/5</b>
                    </span>
                  @endif
                  @if($report->current_comment)
                    <span>"{{ $report->current_comment }}"</span>
                  @endif
                </div>
              @endif
            </div>
          @endforeach
        </div>
      @endif
    </div>
  </div>

  <script type="application/json" id="page-data">@json(['route' => $routeMap])</script>
@endsection

@push('scripts')
  @if($truck)
    <script src="{{ asset('js/collector.js') }}"></script>
  @endif
@endpush

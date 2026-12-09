@extends('layouts.admin')

@section('title', 'Collection Monitoring')

@section('content')
  <h1>Collection Monitoring</h1>
  <p class="subtitle">
    Manage today's 5-person truck crews, track route collection progress, and read collector notes.
  </p>

  <div class="card">
    <div class="page-head tight-head">
      <h3>👥 Today's Crew Deployment ({{ $todayLabel }})</h3>
    </div>
    <p class="subtitle no-top-margin">
      If a truck is short-handed today, mark absent members as <b>Absent</b> and temporarily assign
      <b>Present</b> crew from another truck to cover. Everyone resets to their regular truck
      tomorrow.
    </p>

    <div class="grid grid-two align-start">
      @foreach($trucks as $truck)
        @php
          $summary = $crewSummaries[$truck->id];
        @endphp
        <div class="crew-card">
          <div class="route-card-head">
            <span class="pill">
              <i class="dot" data-color="{{ $truck->color }}"></i>
              {{ $truck->label }}
            </span>
            <div class="actions">
              <span
                @if($summary['needs_cover'])
                  class="badge badge-Maintenance"
                @else
                  class="badge badge-Active"
                @endif
              >
                {{ $summary['present_count'] }}/{{ $summary['regular_count'] }} present
              </span>
              @if($truck->status === 'Maintenance')
                <span class="badge badge-Reopened">Maintenance</span>
              @elseif($summary['needs_driver'])
                <span class="badge badge-Reopened">Needs driver</span>
              @elseif($summary['needs_cover'])
                <span class="badge badge-Reopened">Needs cover</span>
              @endif
              @if($truck->status !== 'Maintenance' && $truck->crewMembers->count() > 0)
                @php
                  $movedOutCount = count($summary['moved_out_helpers']);
                  $allPresentConfirm = '';
                  if ($movedOutCount > 0) {
                      $allPresentConfirm = 'Mark all regular crew of '
                        . $truck->label
                        . ' Present? '
                        . $movedOutCount
                        . ' helper(s) covering another truck will return to '
                        . $truck->label
                        . '.';
                  }
                @endphp
                <form
                  method="POST"
                  action="{{ route('cgso.collections.truck.all-present', $truck) }}"
                  class="inline-form"
                  @if($allPresentConfirm !== '')
                    data-confirm="{{ $allPresentConfirm }}"
                  @endif
                >
                  @csrf
                  <button class="button small" type="submit">✓ All Present</button>
                </form>
              @endif
            </div>
          </div>

          <div class="crew-lead">
            <div>
              <b>Lead / Driver:</b>
              @if($summary['driver_name'])
                {{ $summary['driver_name'] }}
              @else
                <span class="subtitle">No driver assigned</span>
              @endif
              @if($summary['backup_active'])
                <span class="badge badge-OnRoute">
                  Backup driving: {{ $summary['backup_driver_name'] }}
                </span>
              @elseif($summary['driver_status'] === 'Absent' && $summary['driver_name'])
                <span class="badge badge-Reopened">No backup assigned</span>
              @elseif($summary['backup_driver_name'])
                <small class="subtitle">· Backup: {{ $summary['backup_driver_name'] }}</small>
              @endif
            </div>

            @if($truck->collector && $truck->status !== 'Maintenance')
              <form
                method="POST"
                action="{{ route('cgso.collections.truck.driver-status', $truck) }}"
                class="toggle-group"
              >
                @csrf
                <button
                  name="status"
                  value="Present"
                  type="submit"
                  @if($summary['driver_status'] === 'Present')
                    class="on-Done"
                  @endif
                >
                  Present
                </button>
                <button
                  name="status"
                  value="Absent"
                  type="submit"
                  @if($summary['driver_status'] === 'Absent')
                    class="on-Absent"
                  @endif
                >
                  Absent
                </button>
              </form>
            @endif
          </div>

          @foreach($summary['present_helpers'] as $helper)
            @if($helper['is_covering'])
              <div class="crew-covering-row">
                <span>✔ {{ $helper['name'] }}</span>
                <span class="badge badge-OnRoute">Covering from {{ $helper['from_truck'] }}</span>
              </div>
            @endif
          @endforeach

          @foreach($truck->crewMembers as $member)
            @php
              $deployment = null;
              if (isset($deploymentsByMember[$member->id])) {
                  $deployment = $deploymentsByMember[$member->id];
              }
              $memberStatus = $member->todayStatus($deployment);
              $memberTruckId = $member->todayTruckId($deployment);
              if (! $memberTruckId) {
                  $memberTruckId = $truck->id;
              }
              $homeInMaintenance = $truck->status === 'Maintenance';
            @endphp
            <div class="crew-row">
              <span class="crew-name">{{ $member->name }}</span>

              <form
                method="POST"
                action="{{ route('cgso.collections.crew.update', $member) }}"
                class="toggle-group"
              >
                @csrf
                @if(! $homeInMaintenance || (int) $memberTruckId !== (int) $truck->id)
                  <input type="hidden" name="assigned_truck_id" value="{{ $memberTruckId }}">
                @endif
                <button
                  name="status"
                  value="Present"
                  type="submit"
                  @if($memberStatus === 'Present')
                    class="on-Done"
                  @endif
                  @if($homeInMaintenance && (int) $memberTruckId === (int) $truck->id)
                    disabled
                  @endif
                >
                  Present
                </button>
                <button
                  name="status"
                  value="Absent"
                  type="submit"
                  @if($memberStatus === 'Absent')
                    class="on-Absent"
                  @endif
                >
                  Absent
                </button>
              </form>

              @if($memberStatus === 'Present')
                <form
                  method="POST"
                  action="{{ route('cgso.collections.crew.update', $member) }}"
                  class="inline-form"
                >
                  @csrf
                  <input type="hidden" name="status" value="Present">
                  <select
                    name="assigned_truck_id"
                    data-autosubmit
                    class="select-auto"
                    aria-label="Assigned truck today for {{ $member->name }}"
                  >
                    @if($homeInMaintenance)
                      <option
                        value=""
                        @selected((int) $memberTruckId === (int) $truck->id)
                        disabled
                      >
                        — Move to cover —
                      </option>
                    @endif
                    @foreach($availableTrucks as $targetTruck)
                      <option
                        value="{{ $targetTruck->id }}"
                        @selected((int) $memberTruckId === (int) $targetTruck->id)
                      >
                        @if((int) $targetTruck->id === (int) $truck->id)
                          {{ $targetTruck->label }} (Regular)
                        @else
                          Cover {{ $targetTruck->label }}
                        @endif
                      </option>
                    @endforeach
                  </select>
                </form>
              @else
                <span class="crew-absent-note">Marked Absent</span>
              @endif
            </div>
          @endforeach
        </div>
      @endforeach
    </div>
  </div>

  <br>

  <div class="grid grid-two align-start">
    <div class="card">
      <h3>☰ Today's Collection Progress</h3>

      @forelse($routes as $route)
        @php
          $totalAreas = $route->areas->count();
          $doneAreas = $route->areas->where('today_status', 'Done')->count();
          $collectingAreas = $route->areas->where('today_status', 'Collecting')->count();
          $percentDone = 0;
          if ($totalAreas > 0) {
              $percentDone = round($doneAreas / $totalAreas * 100);
          }
        @endphp

        <div class="route-card">
          <div class="route-card-bar" data-color="{{ $route->truck_color }}"></div>
          <div class="route-card-body">
            <div class="route-card-head">
              <div>
                <span class="pill">
                  <i class="dot" data-color="{{ $route->truck_color }}"></i>
                  {{ $route->truck_label }} — {{ $route->name }}
                </span>
                <div class="route-card-meta">
                  📍 Barangay {{ $route->barangay_name }}
                  @if($route->truck && $route->truck->collector)
                    · 🧑‍🔧 {{ $route->truck->collector->name }}
                  @endif
                </div>
              </div>

              <div class="route-card-count">
                <b>{{ $doneAreas }}/{{ $totalAreas }}</b>
                <small>done</small>
              </div>
            </div>

            <div class="progress-track" title="{{ $percentDone }}% done">
              <div class="progress-fill" data-width="{{ $percentDone }}"></div>
            </div>

            @if($collectingAreas > 0)
              <small class="route-card-live">
                ● {{ $collectingAreas }} street(s) being collected now
              </small>
            @endif

            @if($route->problem)
              <div class="notice-box">
                <b>Needs reassignment.</b> {{ $route->problem }}
                <a href="{{ route('cgso.routes.edit', $route) }}">Open this route</a>
              </div>
            @endif

            @forelse($route->areas as $area)
              <div class="area-row area-{{ $area->today_status }}">
                <span>
                  <i class="area-dot"></i>
                  {{ $area->name }}
                </span>
                <span class="badge badge-{{ $area->today_status }}">{{ $area->today_status }}</span>
              </div>
            @empty
              <p class="subtitle">No streets/areas on this route yet.</p>
            @endforelse
          </div>
        </div>
      @empty
        <p class="subtitle">No routes yet.</p>
      @endforelse
    </div>

    <div class="card">
      <h3>📝 Collection Notes</h3>

      <form method="GET" action="{{ route('cgso.collections') }}" class="inline-filter-bar">
        <select name="note_truck_id" aria-label="Filter notes by truck">
          <option value="">All Trucks</option>
          @foreach($trucks as $filterTruck)
            <option
              value="{{ $filterTruck->id }}"
              @selected((string) $noteTruckId === (string) $filterTruck->id)
            >
              {{ $filterTruck->label }}
            </option>
          @endforeach
        </select>
        <input
          type="date"
          name="note_date"
          value="{{ $noteDate }}"
          aria-label="Filter notes by date"
        >
        <button class="button small primary" type="submit">Filter</button>
        @if($noteTruckId !== '' || $noteDate !== '')
          <a class="button small" href="{{ route('cgso.collections') }}">Reset</a>
        @endif
      </form>

      @forelse($notes as $note)
        @php
          $authorName = 'Removed user';
          $authorInitial = '?';
          if ($note->user && $note->user->name) {
              $authorName = $note->user->name;
              $authorInitial = strtoupper(substr($authorName, 0, 1));
          }
        @endphp
        <div class="note-card">
          <div class="note-avatar">{{ $authorInitial }}</div>
          <div class="note-content">
            <div class="note-head">
              <b>{{ $authorName }}</b>
              <span>{{ $note->created_at->format('M j, Y · g:i A') }}</span>
            </div>
            <p class="note-text">{{ $note->note }}</p>
            <div class="note-tags">
              <span class="tag">🚚 {{ $note->truck_text }}</span>
              @if($note->route_text)
                <span class="tag">🗺 {{ $note->route_text }}</span>
              @endif
              @if($note->photo_path)
                <a class="tag tag-link photo-link" href="{{ asset($note->photo_path) }}">
                  📷 View photo
                </a>
              @endif
            </div>
          </div>
        </div>
      @empty
        <p class="subtitle">No collection notes yet.</p>
      @endforelse

      {{ $notes->links() }}
    </div>
  </div>
@endsection

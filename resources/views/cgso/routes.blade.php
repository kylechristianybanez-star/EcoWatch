@extends('layouts.admin')

@section('title', 'Route Assignment')

@section('content')
  @php
    $isEditing = ($route && $route->exists);
    $formAction = route('cgso.routes.store');
    if ($isEditing) {
        $formAction = route('cgso.routes.update', $route);
    }

    $defaultTruckId = '';
    $defaultBarangayId = '';
    $defaultRouteName = '';
    $routeProblem = null;
    if ($isEditing) {
        $defaultTruckId = $route->truck_id;
        $defaultBarangayId = $route->barangay_id;
        $defaultRouteName = $route->name;
        $routeProblem = $route->problem;
    }

    $truckValue = old_text('truck_id', $defaultTruckId);
    $barangayValue = old_text('barangay_id', $defaultBarangayId);
    $routeNameValue = old_text('name', $defaultRouteName);
  @endphp

  <h1>Route Assignment</h1>
  <p class="subtitle">
    Assign a truck to a route, then draw the exact streets it covers directly on the map.
  </p>

  <div class="grid route-grid">
    <form class="card" method="POST" id="route-form" action="{{ $formAction }}">
      @csrf
      @if($isEditing)
        @method('PUT')
      @endif

      <h3>
        @if($isEditing)
          ✎ Edit {{ $route->name }}
        @else
          🚚 Route Details
        @endif
      </h3>

      <div class="field">
        <label for="truck">Truck</label>
        <select name="truck_id" id="truck" required>
          @if(! $trucks->contains('id', (int) $truckValue))
            <option value="" selected>— Select a truck —</option>
          @endif
          @foreach($trucks as $truck)
            <option
              value="{{ $truck->id }}"
              data-truck-color="{{ $truck->color }}"
              @selected($truckValue == $truck->id)
            >
              {{ $truck->select_label }}
            </option>
          @endforeach
        </select>
      </div>

      @if($routeProblem)
        <div class="alert bad" role="alert">
          <b>This route needs reassignment.</b> {{ $routeProblem }}
        </div>
      @endif

      <div class="field">
        <label>Route Name</label>
        <input
          type="text"
          name="name"
          value="{{ $routeNameValue }}"
          placeholder="e.g. Route A"
          required
        >
      </div>

      <div class="field">
        <label>Barangay</label>
        <select name="barangay_id" required>
          @if(! $barangays->contains('id', (int) $barangayValue))
            <option value="" selected>— Select a barangay —</option>
          @endif
          @foreach($barangays as $barangay)
            <option value="{{ $barangay->id }}" @selected($barangayValue == $barangay->id)>
              {{ $barangay->name }}
            </option>
          @endforeach
        </select>
      </div>

      @if($isEditing && $route->schedules->count() > 0)
        <div class="field">
          <label>Linked Schedules</label>
          <ul class="list-small">
            @foreach($route->schedules as $linkedSchedule)
              <li>
                {{ $linkedSchedule->days_label }}, {{ $linkedSchedule->pickup_time_label }}
                @if(! $linkedSchedule->is_active)
                  <span class="badge badge-Inactive">Inactive</span>
                @endif
              </li>
            @endforeach
          </ul>
          <small class="subtitle">
            Manage collection days and pickup times on the
            <a href="{{ route('cgso.schedules') }}">Schedules</a> page.
          </small>
        </div>
      @else
        <p class="subtitle no-top-margin">
          Set collection days and pickup times on the
          <a href="{{ route('cgso.schedules') }}">Schedules</a> page.
        </p>
      @endif

      <div class="field">
        <label>Route Points / Areas (in order)</label>
        <div class="button-row">
          <input type="text" id="street" placeholder="Street / area name">
          <button class="button small" type="button" id="addStreet">Add</button>
        </div>
        <ul id="streets" class="street-list"></ul>
      </div>

      {{-- Keeps the saved path and streets if the map script fails to load. --}}
      <input type="hidden" name="path" id="path" value="{{ json_encode($pageData['path']) }}">
      <input
        type="hidden"
        name="streets"
        id="streetsJson"
        value="{{ json_encode($pageData['streets']) }}"
      >
      <noscript>
        <small class="subtitle">
          JavaScript is off. The saved route points and streets are kept when you save.
        </small>
      </noscript>

      <div class="stack-grid">
        <button class="button primary center-button" type="button" id="drawBtn">✎ Draw Route</button>
        <div class="three-buttons">
          <button class="button small" type="button" id="undo">↶ Undo</button>
          <button class="button small" type="button" id="clear">⌫ Clear</button>
          @if($isEditing)
            <button class="button small danger" type="button" id="deleteRouteBtn">🗑 Delete</button>
          @else
            <span></span>
          @endif
        </div>
        <small class="subtitle" id="drawHint">
          Click "Draw Route", then click points along the streets on the map.
        </small>
        <button class="button primary center-button" type="submit">💾 Save Route</button>
        @if($isEditing)
          <a class="button center-button" href="{{ route('cgso.routes') }}">+ New Route</a>
        @endif
      </div>
    </form>

    <div class="grid">
      <div class="card">
        <div id="map" class="map tall"></div>
        <div class="legend">
          @foreach($routes as $oneRoute)
            @if($oneRoute->is_usable && is_array($oneRoute->path) && count($oneRoute->path) >= 2)
              <span class="pill">
                <i class="dot" data-color="{{ $oneRoute->truck_color }}"></i>
                {{ $oneRoute->truck_label }} — {{ $oneRoute->name }}
              </span>
            @endif
          @endforeach
        </div>
      </div>

      <div class="card">
        <h3>☰ All Assigned Routes</h3>
        <div class="table-wrap table-flat">
          <table>
            <thead>
              <tr>
                <th>Truck</th>
                <th>Route</th>
                <th>Barangay</th>
                <th>Day / Time</th>
                <th>Status</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              @forelse($routes as $oneRoute)
                @php
                  $hasActiveSchedule = false;
                  $shownSchedule = null;
                  foreach ($oneRoute->schedules as $candidateSchedule) {
                      if ($shownSchedule === null) {
                          $shownSchedule = $candidateSchedule;
                      }
                      if ($candidateSchedule->is_active && ! $hasActiveSchedule) {
                          $hasActiveSchedule = true;
                          $shownSchedule = $candidateSchedule;
                      }
                  }
                  $extraScheduleCount = max(0, $oneRoute->schedules->count() - 1);
                @endphp
                <tr>
                  <td>
                    <span class="pill">
                      <i class="dot" data-color="{{ $oneRoute->truck_color }}"></i>
                      {{ $oneRoute->truck_label }}
                    </span>
                  </td>
                  <td>{{ $oneRoute->name }}</td>
                  <td>{{ $oneRoute->barangay_name }}</td>
                  <td>
                    @if($shownSchedule)
                      {{ $shownSchedule->days_label }}, {{ $shownSchedule->pickup_time_label }}
                      @if($extraScheduleCount > 0)
                        <small class="subtitle">(+{{ $extraScheduleCount }} more)</small>
                      @endif
                    @else
                      —
                    @endif
                  </td>
                  <td>
                    @if(! $oneRoute->is_usable)
                      <span class="badge badge-Reopened">Needs reassignment</span>
                    @elseif($hasActiveSchedule)
                      <span class="badge badge-Active">Active</span>
                    @else
                      <span class="badge badge-Inactive">Inactive</span>
                    @endif
                  </td>
                  <td>
                    <a class="button small" href="{{ route('cgso.routes.edit', $oneRoute) }}">Open</a>
                  </td>
                </tr>
              @empty
                <tr>
                  <td colspan="6" class="empty">No routes yet.</td>
                </tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  @if($isEditing)
    <form
      id="del-form"
      method="POST"
      action="{{ route('cgso.routes.destroy', $route) }}"
      data-confirm="Delete this route?"
    >
      @csrf
      @method('DELETE')
    </form>
  @endif

  <script type="application/json" id="page-data">@json($pageData)</script>
@endsection

@push('scripts')
  <script src="{{ asset('js/cgso-routes.js') }}"></script>
@endpush

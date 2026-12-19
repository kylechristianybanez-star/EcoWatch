@php
  // $truck is an existing truck (edit) or an empty one (add).
  $exists = $truck->exists;
  $formId = 'new';
  $modalId = 'addTruck';
  $formAction = route('cgso.trucks.store');
  if ($exists) {
      $formId = 't' . $truck->id;
      $modalId = 'editTruck' . $truck->id;
      $formAction = route('cgso.trucks.update', $truck);
  }

  $useOldValues = (old('_form') === $formId);
  $codeValue = $truck->truck_code;
  $plateValue = $truck->plate_number;
  $capacityValue = $truck->capacity_tons;
  $statusValue = $truck->status;
  $collectorValue = $truck->collector_id;
  $backupCollectorValue = $truck->backup_collector_id;
  $crewValues = [];
  if ($exists) {
      $crewValues = $truck->crewMembers->pluck('name')->all();
  }
  if (! $exists) {
      $codeValue = $nextCode;
      $capacityValue = 10;
      $statusValue = 'Available';
  }
  if ($useOldValues) {
      $codeValue = old_text('truck_code');
      $plateValue = old_text('plate_number');
      $capacityValue = old_text('capacity_tons');
      $statusValue = old_text('status');
      $collectorValue = old_text('collector_id');
      $backupCollectorValue = old_text('backup_collector_id');
      $crewValues = old_list('crew_names', $crewValues);
  }
@endphp

<div
  @if($useOldValues)
    class="modal-bg open"
  @else
    class="modal-bg"
  @endif
  id="{{ $modalId }}"
>
  <div class="modal wide">
    <button class="close" data-close type="button" aria-label="Close">&times;</button>
    <h2>
      @if($exists)
        🚚 Edit {{ $truck->label }}
      @else
        🚚 Add Truck
      @endif
    </h2>
    <p class="subtitle no-top-margin">
      Enter truck information, assign driver accounts, and list up to 4 regular crew helpers.
    </p>

    @include('partials.modal-errors', ['show' => $useOldValues])

    <form method="POST" action="{{ $formAction }}">
      @csrf
      @if($exists)
        @method('PUT')
      @endif
      <input type="hidden" name="_form" value="{{ $formId }}">

      <div class="truck-form-section">
        <div class="truck-form-section-title">Vehicle Details</div>
        <div class="two-columns">
          <div class="field">
            <label>Truck Code (unique)</label>
            <input type="text" name="truck_code" value="{{ $codeValue }}" placeholder="e.g. TRUCK-007" required>
          </div>

          <div class="field">
            <label>Plate Number</label>
            <input type="text" name="plate_number" value="{{ $plateValue }}" placeholder="e.g. ABC-1234" required>
          </div>
        </div>

        @if(! $exists)
          <div class="two-columns">
            <div class="field">
              <label>Capacity (tons)</label>
              <input
                type="number"
                step="0.1"
                min="0"
                name="capacity_tons"
                value="{{ $capacityValue }}"
                required
              >
            </div>

            <div class="field">
              <label>Status</label>
              <select name="status">
                @foreach(\App\Models\Truck::STATUSES as $status)
                  <option @selected($statusValue === $status)>{{ $status }}</option>
                @endforeach
              </select>
            </div>
          </div>
        @else
          <div class="field">
            <label>Capacity (tons)</label>
            <input
              type="number"
              step="0.1"
              min="0"
              name="capacity_tons"
              value="{{ $capacityValue }}"
              required
            >
          </div>
        @endif
      </div>

      <div class="truck-form-section">
        <div class="truck-form-section-title">Driver & Backup Accounts</div>
        <div class="two-columns align-start">
          <div class="field">
            <label>Main Driver / Lead</label>
            <select name="collector_id">
              <option value="">— None —</option>
              @foreach($collectors as $collector)
                <option value="{{ $collector->id }}" @selected($collectorValue == $collector->id)>
                  {{ $collector->name }}
                </option>
              @endforeach
            </select>
            <small class="subtitle">
              Main login account for this truck and crew.
            </small>
          </div>

          <div class="field">
            <label>Backup Collector (optional)</label>
            <select name="backup_collector_id">
              <option value="">— None —</option>
              @foreach($collectors as $collector)
                <option
                  value="{{ $collector->id }}"
                  @selected($backupCollectorValue == $collector->id)
                >
                  {{ $collector->name }}
                </option>
              @endforeach
            </select>
            <small class="subtitle">
              Optional backup login when the main driver is unavailable.
            </small>
          </div>
        </div>
      </div>

      <div class="truck-form-section">
        <div class="truck-form-section-title">Regular Crew Helpers (up to 4)</div>
        <div class="field">
          <div class="two-columns">
            @for($slot = 0; $slot < \App\Models\Truck::MAX_CREW_HELPERS; $slot++)
              @php
                $slotValue = '';
                if (isset($crewValues[$slot])) {
                    $slotValue = $crewValues[$slot];
                }
              @endphp
              <input
                type="text"
                name="crew_names[]"
                value="{{ $slotValue }}"
                maxlength="100"
                placeholder="Collector {{ $slot + 1 }}"
                aria-label="Collector {{ $slot + 1 }}"
              >
            @endfor
          </div>
          <small class="subtitle">
            5 total per truck including the driver. Manage daily attendance on Collection Monitoring.
          </small>
        </div>
      </div>

      <div class="modal-footer-actions">
        <button class="button" data-close type="button">Cancel</button>
        <button class="button primary" type="submit">
          @if($exists)
            Save Changes
          @else
            Add Truck
          @endif
        </button>
      </div>
    </form>
  </div>
</div>

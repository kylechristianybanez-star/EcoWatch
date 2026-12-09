@extends('layouts.admin')

@section('title', 'Trucks')

@section('content')
  <div class="page-head">
    <h1>Truck Management</h1>
    <button class="button primary small" data-open="addTruck" type="button">+ Add Truck</button>
  </div>

  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Truck #</th>
          <th>Code</th>
          <th>Plate</th>
          <th>Capacity</th>
          <th>Driver &amp; Crew (5 per truck)</th>
          <th>Status</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        @forelse($trucks as $truck)
          @php
            $regularCount = $truck->crewMembers->count();
            if ($truck->collector) {
                $regularCount = $regularCount + 1;
            }
            $helperNames = $truck->crewMembers->pluck('name')->implode(', ');
            $capacityText = number_format($truck->capacity_tons, 1);
            if (str_ends_with($capacityText, '.0')) {
                $capacityText = substr($capacityText, 0, -2);
            }
            $deleteConfirm = 'Delete ' . $truck->label
                . '? A truck that still has routes, schedules, notes or report history cannot be deleted.';
          @endphp
          <tr>
            <td>
              <span class="pill">
                <i class="dot" data-color="{{ $truck->color }}"></i>{{ $truck->label }}
              </span>
            </td>
            <td>{{ $truck->truck_code }}</td>
            <td>{{ $truck->plate_number }}</td>
            <td>{{ $capacityText }} tons</td>
            <td>
              <div>
                @if($truck->collector)
                  <b>{{ $truck->collector->name }}</b>
                @else
                  <span class="subtitle">No driver assigned</span>
                @endif
                <span class="badge badge-role">{{ $regularCount }}/5 crew</span>
              </div>
              @if($truck->backupCollector)
                <div>
                  <small class="subtitle">Backup login: {{ $truck->backupCollector->name }}</small>
                </div>
              @endif
              @if($helperNames !== '')
                <small class="subtitle">Crew: {{ $helperNames }}</small>
              @endif
            </td>
            <td>
              <form method="POST" action="{{ route('cgso.trucks.status', $truck) }}">
                @csrf
                @method('PATCH')
                <select name="status" data-autosubmit class="select-auto" aria-label="Truck status">
                  @foreach(\App\Models\Truck::STATUSES as $status)
                    <option @selected($truck->status === $status)>{{ $status }}</option>
                  @endforeach
                </select>
              </form>
            </td>
            <td>
              <div class="actions">
                <button
                  class="button small icon"
                  data-open="editTruck{{ $truck->id }}"
                  type="button"
                  title="Edit"
                  aria-label="Edit truck"
                >
                  ✎
                </button>
                <form
                  method="POST"
                  action="{{ route('cgso.trucks.destroy', $truck) }}"
                  data-confirm="{{ $deleteConfirm }}"
                >
                  @csrf
                  @method('DELETE')
                  <button class="button small danger icon" title="Delete" aria-label="Delete truck">
                    🗑
                  </button>
                </form>
              </div>
            </td>
          </tr>
        @empty
          <tr>
            <td colspan="7" class="empty">No trucks yet.</td>
          </tr>
        @endforelse
      </tbody>
    </table>
  </div>

  @foreach($trucks as $truck)
    @include('cgso.truck-modal')
  @endforeach

  @include('cgso.truck-modal', ['truck' => $newTruck])
@endsection

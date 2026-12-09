@extends('layouts.app')

@section('title', 'My Reports')

@section('content')
  <div class="container">
    <div class="page-head">
      <h1>My Reports</h1>
      <a class="button primary small" href="{{ route($role . '.reports.create') }}">+ Report a Problem</a>
    </div>

    @include('partials.flash')

    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>ID</th>
            <th>Category</th>
            <th>Location</th>
            <th>Date</th>
            <th>Status</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          @forelse($reports as $report)
            <tr>
              <td>{{ $report->code }}</td>
              <td>{{ $report->category }}</td>
              <td>{{ $report->location_text }}</td>
              <td>{{ $report->created_at->format('Y-m-d') }}</td>
              <td><span class="badge {{ $report->badge_class }}">{{ $report->status }}</span></td>
              <td>
                <div class="actions">
                  <button class="button small" data-open="rep{{ $report->id }}" type="button">
                    View
                  </button>
                  @if($report->status === 'Pending')
                    <a
                      class="button small"
                      href="{{ route($role . '.reports.edit', $report) }}"
                    >
                      Edit
                    </a>
                    <form
                      method="POST"
                      action="{{ route($role . '.reports.destroy', $report) }}"
                      class="inline-form"
                      data-confirm="Cancel and delete Pending report {{ $report->code }}?"
                    >
                      @csrf
                      @method('DELETE')
                      <button class="button small danger" type="submit">Cancel</button>
                    </form>
                  @endif
                </div>
              </td>
            </tr>
          @empty
            <tr>
              <td colspan="6" class="empty">You have not submitted any reports yet.</td>
            </tr>
          @endforelse
        </tbody>
      </table>
    </div>

    {{ $reports->links() }}

    @if($role === 'official')
      <br>
      <h2>
        Other reports in Barangay {{ auth()->user()->barangay->name ?? 'your barangay' }}
      </h2>
      <form method="GET" action="{{ route('official.reports') }}" class="inline-filter-bar">
        <input
          type="text"
          name="barangay_search"
          value="{{ $barangaySearch }}"
          placeholder="Search ID, location, or reporter"
          aria-label="Search barangay reports"
        >
        <select name="barangay_status" aria-label="Filter barangay reports by status">
          <option value="">All Statuses</option>
          @foreach(\App\Models\Report::STATUSES as $statusOption)
            <option @selected($barangayStatus === $statusOption)>{{ $statusOption }}</option>
          @endforeach
        </select>
        <button class="button small primary" type="submit">Filter</button>
        @if($barangaySearch !== '' || $barangayStatus !== '')
          <a class="button small" href="{{ route('official.reports') }}">Reset</a>
        @endif
      </form>
      <br>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>ID</th>
              <th>Category</th>
              <th>Reported by</th>
              <th>Date</th>
              <th>Status</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            @forelse($barangayReports as $report)
              <tr>
                <td>{{ $report->code }}</td>
                <td>{{ $report->category }}</td>
                <td>{{ $report->user->name ?? 'Removed user' }}</td>
                <td>{{ $report->created_at->format('Y-m-d') }}</td>
                <td>
                  <span class="badge {{ $report->badge_class }}">{{ $report->status }}</span>
                </td>
                <td>
                  <button class="button small" data-open="rep{{ $report->id }}" type="button">
                    View
                  </button>
                </td>
              </tr>
            @empty
              <tr>
                <td colspan="6" class="empty">No other reports in your barangay.</td>
              </tr>
            @endforelse
          </tbody>
        </table>
      </div>

      {{ $barangayReports->links() }}
    @endif
  </div>

  @foreach($reports as $report)
    @include('citizen.report-modal')
  @endforeach

  @if($barangayReports)
    @foreach($barangayReports as $report)
      @include('citizen.report-modal')
    @endforeach
  @endif
@endsection

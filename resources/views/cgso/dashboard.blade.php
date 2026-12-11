@extends('layouts.admin')

@section('title', 'CGSO Dashboard')

@section('content')
  <h1>CGSO Dashboard</h1>
  <p class="subtitle">City General Services Office — garbage collection overview.</p>

  <div class="todo-row">
    <a href="{{ route('cgso.reports', ['status' => 'Pending']) }}">
      <b>{{ $todoCounts['pending'] }}</b> new reports to assign
    </a>
    <a href="{{ route('cgso.reports', ['status' => 'For Verification']) }}">
      <b>{{ $todoCounts['verification'] }}</b> waiting for verification
    </a>
    <a href="{{ route('cgso.reports', ['needs_collector' => 1]) }}">
      <b>{{ $todoCounts['needsCollector'] }}</b> older reports without a collector
    </a>
    <a href="{{ route('cgso.reports', ['feedback' => 'not_resolved']) }}">
      <b>{{ $todoCounts['feedback'] }}</b> "Not Resolved" feedback to review
    </a>
  </div>

  <div class="print-header">
    <h2>EcoWatch Surigao City — {{ $periodInfo['label'] }}</h2>
    <p class="subtitle">Printed on {{ now()->format('M j, Y g:i A') }}</p>
  </div>

  <div class="grid grid-four no-print">
    @foreach($stats as $label => $value)
      <div class="card stat">
        <b>{{ $value }}</b>
        <span>{{ $label }}</span>
      </div>
    @endforeach
  </div>

  <br class="no-print">

  <div class="card">
    <div class="report-period-bar">
      <div>
        <h3>📊 Detailed Summary Report — {{ $periodInfo['label'] }}</h3>
        <p class="subtitle no-top-margin">
          Filter reports by today, week, month, year, or custom From–To date range, barangay, and status.
        </p>
      </div>

      <div class="actions no-print">
        @php
          $exportParams = [
              'period' => $periodInfo['period'],
              'week_date' => $periodInfo['weekDate'],
              'month' => $periodInfo['monthValue'],
              'year' => $periodInfo['yearValue'],
              'date_from' => $periodInfo['dateFrom'],
              'date_to' => $periodInfo['dateTo'],
              'barangay_id' => $selectedBarangayId,
              'status' => $selectedStatus,
          ];
        @endphp
        <a class="button small" href="{{ route('cgso.dashboard.export', $exportParams) }}">
          ⬇ Export CSV
        </a>
        <button class="button small" type="button" id="printSummaryButton">
          🖨 Print Report
        </button>
      </div>
    </div>

    <div class="report-period-tabs no-print">
      @php
        $periodTabs = [
            'all' => 'All Time',
            'daily' => 'Today',
            'weekly' => 'Weekly',
            'monthly' => 'Monthly',
            'yearly' => 'Yearly',
            'custom' => 'Custom (From - To)',
        ];
      @endphp
      @foreach($periodTabs as $tabKey => $tabLabel)
        <a
          href="{{ route('cgso.dashboard', ['period' => $tabKey, 'barangay_id' => $selectedBarangayId, 'status' => $selectedStatus]) }}"
          @if($periodInfo['period'] === $tabKey)
            class="button small primary"
          @else
            class="button small"
          @endif
        >
          {{ $tabLabel }}
        </a>
      @endforeach
    </div>

    <form method="GET" action="{{ route('cgso.dashboard') }}" class="report-period-form no-print">
      <input type="hidden" name="period" value="{{ $periodInfo['period'] }}">

      @if($periodInfo['period'] === 'weekly')
        <label for="period-week">Week containing</label>
        <input
          id="period-week"
          type="date"
          name="week_date"
          value="{{ $periodInfo['weekDate'] }}"
        >
      @elseif($periodInfo['period'] === 'monthly')
        <label for="period-month">Month</label>
        <input
          id="period-month"
          type="month"
          name="month"
          value="{{ $periodInfo['monthValue'] }}"
        >
      @elseif($periodInfo['period'] === 'yearly')
        <label for="period-year">Year</label>
        <input
          id="period-year"
          type="number"
          name="year"
          min="2020"
          max="2100"
          value="{{ $periodInfo['yearValue'] }}"
        >
      @elseif($periodInfo['period'] === 'custom')
        <label for="period-from">From</label>
        <input
          id="period-from"
          type="date"
          name="date_from"
          value="{{ $periodInfo['dateFrom'] }}"
        >
        <label for="period-to">To</label>
        <input
          id="period-to"
          type="date"
          name="date_to"
          value="{{ $periodInfo['dateTo'] }}"
        >
      @endif

      <label for="filter-barangay">Barangay</label>
      <select id="filter-barangay" name="barangay_id">
        <option value="">All Barangays</option>
        @foreach($barangays as $barangay)
          <option value="{{ $barangay->id }}" @selected($selectedBarangayId === $barangay->id)>
            {{ $barangay->name }}
          </option>
        @endforeach
      </select>

      <label for="filter-status">Status</label>
      <select id="filter-status" name="status">
        <option value="">All Statuses</option>
        @foreach(\App\Models\Report::STATUSES as $statusOption)
          <option @selected($selectedStatus === $statusOption)>{{ $statusOption }}</option>
        @endforeach
      </select>

      <button class="button small primary" type="submit">Apply</button>
      @if($periodInfo['period'] !== 'all' || $selectedBarangayId !== null || $selectedStatus !== '')
        <a class="button small" href="{{ route('cgso.dashboard') }}">Reset</a>
      @endif
    </form>

    <div class="grid grid-five">
      <div class="stat">
        <b>{{ $reportSummary['total'] }}</b>
        <span>Total Reports</span>
      </div>
      <div class="stat">
        <b>{{ $reportSummary['pending'] }}</b>
        <span>Pending / Not Resolved</span>
      </div>
      <div class="stat">
        <b>{{ $reportSummary['resolved'] }}</b>
        <span>Resolved / Closed</span>
      </div>
      <div class="stat">
        <b>{{ $reportSummary['in_progress'] }}</b>
        <span>In Progress / Verification</span>
      </div>
      <div class="stat">
        <b>
          @if($reportSummary['avg_rating'] !== null)
            {{ $reportSummary['avg_rating'] }} ★
          @else
            —
          @endif
        </b>
        <span>
          Avg Rating
          @if($reportSummary['rated_count'] > 0)
            ({{ $reportSummary['rated_count'] }} rated)
          @else
            ({{ $reportSummary['resolution_rate'] }}% resolved)
          @endif
        </span>
      </div>
    </div>

    <div class="status-breakdown-row">
      @foreach($statusCounts as $statusName => $statusTotal)
        @php
          $pillClass = str_replace(' ', '', $statusName);
        @endphp
        <div class="status-pill">
          <span class="badge badge-{{ $pillClass }}">{{ $statusName }}</span>
          <b>{{ $statusTotal }}</b>
        </div>
      @endforeach
    </div>
  </div>

  <br>

  <div class="grid grid-two">
    <div class="card">
      <h3>Reports by Category</h3>
      <p class="subtitle no-top-margin">{{ $periodInfo['label'] }}</p>
      <div class="chart-box">
        <canvas id="chartCategory"></canvas>
      </div>
    </div>

    <div class="card">
      <h3>Reports by Barangay</h3>
      <p class="subtitle no-top-margin">{{ $periodInfo['label'] }}</p>
      <div class="chart-box">
        <canvas id="chartBarangay"></canvas>
      </div>
    </div>
  </div>

  @if(count($dailyBreakdown) > 0)
    <br>

    <div class="card">
      <h3>📅 Daily Report Breakdown — {{ $periodInfo['label'] }}</h3>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Date</th>
              <th>Total</th>
              <th>Pending</th>
              <th>In Progress / Verification</th>
              <th>Resolved / Closed</th>
              <th>Not Resolved</th>
            </tr>
          </thead>
          <tbody>
            @foreach($dailyBreakdown as $day)
              <tr>
                <td><b>{{ $day['date_label'] }}</b></td>
                <td><b>{{ $day['total'] }}</b></td>
                <td>{{ $day['pending'] }}</td>
                <td>{{ $day['ongoing'] }}</td>
                <td>{{ $day['resolved_closed'] }}</td>
                <td>{{ $day['not_resolved'] }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </div>
  @endif

  <br>

  <div class="card">
    <h3>Reports Included in {{ $periodInfo['label'] }}</h3>
    @if($reportSummary['total'] > $summaryRows->count())
      <p class="subtitle no-top-margin">
        Showing latest {{ $summaryRows->count() }} of {{ $reportSummary['total'] }} reports.
        Use Export CSV for the complete list.
      </p>
    @endif
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>ID</th>
            <th>Date</th>
            <th>Barangay & Location</th>
            <th>Category</th>
            <th>Reported By</th>
            <th>Collector & Truck</th>
            <th>Status</th>
            <th>Rating & Comment</th>
          </tr>
        </thead>
        <tbody>
          @forelse($summaryRows as $row)
            @php
              $rowBarangay = 'Unknown';
              if ($row->barangay) {
                  $rowBarangay = $row->barangay->name;
              }
              $rowReporter = 'Unknown';
              $rowReporterRole = '';
              if ($row->user) {
                  $rowReporter = $row->user->name;
                  $rowReporterRole = $row->user->roleLabel();
              }
              $rowCollector = 'Unassigned';
              if ($row->collector) {
                  $rowCollector = $row->collector->name;
              }
              $rowTruck = '';
              if ($row->truck) {
                  $rowTruck = $row->truck->label;
              }
              $rowBadgeClass = str_replace(' ', '', $row->status);
            @endphp
            <tr>
              <td><b>{{ $row->code }}</b></td>
              <td>{{ $row->created_at->format('M j, Y') }}</td>
              <td>
                <b>{{ $rowBarangay }}</b>
                <div class="table-subtext">{{ $row->location_text }}</div>
              </td>
              <td>{{ $row->category }}</td>
              <td>
                <b>{{ $rowReporter }}</b>
                @if($rowReporterRole !== '')
                  <div class="table-subtext">{{ $rowReporterRole }}</div>
                @endif
              </td>
              <td>
                {{ $rowCollector }}
                @if($rowTruck !== '')
                  <div class="table-subtext">{{ $rowTruck }}</div>
                @endif
              </td>
              <td>
                <span class="badge badge-{{ $rowBadgeClass }}">{{ $row->status }}</span>
              </td>
              <td>
                @if($row->feedback_rating)
                  <span class="star-display">{{ $row->starsText() }}</span>
                  <b>{{ $row->feedback_rating }}/5</b>
                @else
                  <span class="subtitle">—</span>
                @endif
                @if($row->feedback_comment)
                  <div class="table-subtext">"{{ $row->feedback_comment }}"</div>
                @endif
              </td>
            </tr>
          @empty
            <tr>
              <td colspan="8" class="empty">No garbage reports recorded for this period.</td>
            </tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>

  @php
    $chartData = ['byCategory' => $byCategory, 'byBarangay' => $byBarangay];
  @endphp
  <script type="application/json" id="page-data">
    @json($chartData)
  </script>
@endsection

@push('scripts')
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
  <script src="{{ asset('js/cgso-dashboard.js') }}"></script>
@endpush

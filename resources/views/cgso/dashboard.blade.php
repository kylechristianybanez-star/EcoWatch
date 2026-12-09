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
        <h3>📊 Summary Report — {{ $periodInfo['label'] }}</h3>
        <p class="subtitle no-top-margin">
          Filter report statistics by week, month, or year, or print this summary.
        </p>
      </div>

      <div class="actions no-print">
        @php
          $exportParams = [
              'period' => $periodInfo['period'],
              'week_date' => $periodInfo['weekDate'],
              'month' => $periodInfo['monthValue'],
              'year' => $periodInfo['yearValue'],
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
            'weekly' => 'Weekly',
            'monthly' => 'Monthly',
            'yearly' => 'Yearly',
        ];
      @endphp
      @foreach($periodTabs as $tabKey => $tabLabel)
        <a
          href="{{ route('cgso.dashboard', ['period' => $tabKey]) }}"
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

    @if($periodInfo['period'] !== 'all')
      <form method="GET" action="{{ route('cgso.dashboard') }}" class="report-period-form no-print">
        <input type="hidden" name="period" value="{{ $periodInfo['period'] }}">

        @if($periodInfo['period'] === 'weekly')
          <label for="period-week">Week containing date</label>
          <input
            id="period-week"
            type="date"
            name="week_date"
            value="{{ $periodInfo['weekDate'] }}"
          >
        @elseif($periodInfo['period'] === 'monthly')
          <label for="period-month">Select Month</label>
          <input
            id="period-month"
            type="month"
            name="month"
            value="{{ $periodInfo['monthValue'] }}"
          >
        @else
          <label for="period-year">Select Year</label>
          <input
            id="period-year"
            type="number"
            name="year"
            min="2020"
            max="2100"
            value="{{ $periodInfo['yearValue'] }}"
          >
        @endif

        <button class="button small primary" type="submit">Apply</button>
      </form>
    @endif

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
        <b>{{ $reportSummary['resolution_rate'] }}%</b>
        <span>Resolution Rate</span>
      </div>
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
            <th>Barangay</th>
            <th>Category</th>
            <th>Status</th>
            <th>Collector</th>
          </tr>
        </thead>
        <tbody>
          @forelse($summaryRows as $row)
            @php
              $rowBarangay = 'Unknown';
              if ($row->barangay) {
                  $rowBarangay = $row->barangay->name;
              }
              $rowCollector = 'Unassigned';
              if ($row->collector) {
                  $rowCollector = $row->collector->name;
              }
              $rowBadgeClass = str_replace(' ', '', $row->status);
            @endphp
            <tr>
              <td><b>{{ $row->code }}</b></td>
              <td>{{ $row->created_at->format('M j, Y') }}</td>
              <td>{{ $rowBarangay }}</td>
              <td>{{ $row->category }}</td>
              <td>
                <span class="badge badge-{{ $rowBadgeClass }}">{{ $row->status }}</span>
              </td>
              <td>{{ $rowCollector }}</td>
            </tr>
          @empty
            <tr>
              <td colspan="6" class="empty">No garbage reports recorded for this period.</td>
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

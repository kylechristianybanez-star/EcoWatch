<div class="item-box spaced">
  <div class="report-head">
    <b>{{ $report->code }} — {{ $report->category }}</b>
    <span class="badge {{ $report->badge_class }}">{{ $report->status }}</span>
  </div>

  <div class="info-card info-card-four">
    <div class="info-row">
      <span class="info-icon">📍</span>
      <div>
        <small>Location</small>
        <b>{{ $report->location_text }}</b>
        <em>{{ $report->barangay->name ?? 'Unknown barangay' }}</em>
        @if($report->lat && $report->lng)
          @php
            $collectorPinUrl = 'https://www.openstreetmap.org/?mlat='
              . $report->lat
              . '&mlon='
              . $report->lng
              . '#map=17/'
              . $report->lat
              . '/'
              . $report->lng;
          @endphp
          <a class="map-pin-link" href="{{ $collectorPinUrl }}" target="_blank" rel="noopener">
            📍 Open Pin on Map ({{ round($report->lat, 5) }}, {{ round($report->lng, 5) }})
          </a>
        @endif
      </div>
    </div>

    <div class="info-row">
      <span class="info-icon">🚚</span>
      <div>
        <small>Assigned Truck</small>
        <b>
          @if($report->truck)
            {{ $report->truck->label }}
          @else
            None
          @endif
        </b>
      </div>
    </div>

    <div class="info-row">
      <span class="info-icon">📅</span>
      <div>
        <small>Target Date</small>
        <b>
          @if($report->target_date)
            {{ $report->target_date->format('M j, Y') }}
          @else
            Not set
          @endif
        </b>
      </div>
    </div>
  </div>

  @if($report->description)
    <div class="report-note">
      <small>📝 Problem Description (written by the reporter)</small>
      <p>{{ $report->description }}</p>
    </div>
  @endif

  @if($report->instructions)
    <div class="report-note instruction-note">
      <small>📋 Instructions from the CGSO Administrator</small>
      <p>{{ $report->instructions }}</p>
    </div>
  @endif

  @if($report->photo_path)
    <div class="photo-strip">
      <div>
        <small>Reporter's photo (click to enlarge)</small>
        <a href="{{ asset($report->photo_path) }}">
          <img class="photo" src="{{ asset($report->photo_path) }}" alt="Original report photo">
        </a>
      </div>
    </div>
  @endif

  @if($report->status === 'Assigned')
    <form method="POST" action="{{ route('collector.reports.start', $report) }}">
      @csrf
      <button class="button primary" type="submit">▶ Start Cleanup</button>
      <small class="subtitle">
        Click this when you begin cleaning. You will then upload before and after photos.
      </small>
    </form>
  @elseif($report->status === 'Reopened')
    <div class="alert bad">
      <b>The CGSO Administrator reopened this report.</b><br>
      Reason: {{ $report->rejection_reason }}
    </div>
    <form method="POST" action="{{ route('collector.reports.start', $report) }}">
      @csrf
      <button class="button primary" type="submit">▶ Resume Cleanup</button>
      <small class="subtitle">Correct the cleanup, then upload new before and after photos.</small>
    </form>
  @elseif($report->status === 'In Progress')
    @php
      $remarksValue = '';
      if (old('_form') === 'ev' . $report->id) {
          $remarksValue = old_text('remarks');
      }
    @endphp
    <form
      method="POST"
      action="{{ route('collector.reports.evidence', $report) }}"
      enctype="multipart/form-data"
    >
      @csrf
      <input type="hidden" name="_form" value="ev{{ $report->id }}">

      <div class="two-columns">
        <div class="field">
          <label for="before-{{ $report->id }}">Before Photo</label>
          <input
            type="file"
            id="before-{{ $report->id }}"
            name="before_photo"
            accept="image/jpeg,image/png,image/webp"
            required
          >
          <small class="subtitle">Upload a photo before starting cleanup.</small>
        </div>

        <div class="field">
          <label for="after-{{ $report->id }}">After Photo</label>
          <input
            type="file"
            id="after-{{ $report->id }}"
            name="after_photo"
            accept="image/jpeg,image/png,image/webp"
            required
          >
          <small class="subtitle">Upload a photo after cleanup.</small>
        </div>
      </div>

      <div class="field">
        <label for="remarks-{{ $report->id }}">Remarks (optional)</label>
        <input
          type="text"
          id="remarks-{{ $report->id }}"
          name="remarks"
          maxlength="500"
          value="{{ $remarksValue }}"
          placeholder="Anything the administrator should know"
        >
      </div>

      <button class="button primary" type="submit">Submit for Verification</button>
      <small class="subtitle">Send your cleanup evidence to the administrator for review.</small>
    </form>
  @elseif($report->status === 'For Verification')
    <div class="alert ok">Waiting for the CGSO Administrator to verify your cleanup.</div>
    @if($report->before_photo && $report->after_photo)
      <div class="photo-strip">
        <div>
          <small>Your before photo</small>
          <a href="{{ asset($report->before_photo) }}">
            <img class="photo" src="{{ asset($report->before_photo) }}" alt="Before photo">
          </a>
        </div>
        <div>
          <small>Your after photo</small>
          <a href="{{ asset($report->after_photo) }}">
            <img class="photo" src="{{ asset($report->after_photo) }}" alt="After photo">
          </a>
        </div>
      </div>
    @endif
  @elseif($report->status === 'Not Resolved')
    <div class="notice-box">
      <b>Resident reported this as Not Resolved.</b>
      Please wait for the CGSO Administrator to review the feedback or reopen the report for another
      cleanup.
    </div>
  @else
    <div class="notice-box">This report is currently <b>{{ $report->status }}</b>.</div>
  @endif
</div>

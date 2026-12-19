@php
  // Keep what the administrator typed only for the report whose form had an error.
  $formIsOpen = (session('open') == $report->id);
  $selectedCollector = $report->collector_id;
  $selectedTruck = $report->assigned_truck_id;
  $targetDate = '';
  if ($report->target_date) {
      $targetDate = $report->target_date->format('Y-m-d');
  }
  $instructions = $report->instructions;
  $reasonValue = '';
  $approveRemarks = '';
  $rejectionValue = '';
  $reopenValue = '';
  $followupValue = '';
  if ($formIsOpen) {
      if (old('_form') === 'assign' . $report->id || session()->hasOldInput('collector_id')) {
          $selectedCollector = old_text('collector_id');
          $selectedTruck = old_text('assigned_truck_id');
          $targetDate = old_text('target_date');
          $instructions = old_text('instructions');
      }
      $reasonValue = old_text('reason');
      $approveRemarks = old_text('remarks');
      $rejectionValue = old_text('rejection_reason');
      $reopenValue = old_text('reopen_reason');
      $followupValue = old_text('followup_note');
  }
  $canAssign = $report->canBeAssigned();
  $currentFeedback = $report->current_feedback;
@endphp

<div
  @if($formIsOpen)
    class="modal-bg open"
  @else
    class="modal-bg"
  @endif
  id="rep{{ $report->id }}"
>
  <div class="modal wide">
    <button class="close" data-close type="button" aria-label="Close">&times;</button>
    <h2>{{ $report->code }} — {{ $report->category }}</h2>

    @include('partials.modal-errors', ['show' => $formIsOpen])

    @if($formIsOpen && session('success'))
      <div class="alert ok" role="status">{{ session('success') }}</div>
    @endif

    <p><span class="badge {{ $report->badge_class }}">{{ $report->status }}</span></p>

    @if($report->status === 'Reopened')
      <div class="notice-box">
        <b>What happens next:</b>
        @if($report->collector)
          {{ $report->collector->name }} sees this report in "My Assigned Reports" with a
          "Resume Cleanup" button. After the new cleanup photos are sent, the report returns
          to "For Verification" and you can approve or reject it again.
        @else
          No collector is assigned. Assign one below.
        @endif
      </div>
    @elseif($report->status === 'Not Resolved')
      <div class="notice-box">
        <b>What to do:</b> The resident says the problem is still there. Write a follow-up note,
        or use "Reopen this Report" to send the collector back to clean again.
      </div>
    @endif

    <div class="info-card">
      <div class="info-row">
        <span class="info-icon">📍</span>
        <div>
          <small>Location</small>
          <b>{{ $report->location_text }}</b>
          <em>{{ $report->barangay->name ?? 'Unknown barangay' }}</em>
          @if($report->lat && $report->lng)
            @php
              $mapPinUrl = 'https://www.openstreetmap.org/?mlat='
                . $report->lat
                . '&mlon='
                . $report->lng
                . '#map=17/'
                . $report->lat
                . '/'
                . $report->lng;
            @endphp
            <a class="map-pin-link" href="{{ $mapPinUrl }}" target="_blank" rel="noopener">
              📍 Open Pin on Map
            </a>
          @endif
        </div>
      </div>

      <div class="info-row">
        <span class="info-icon">👤</span>
        <div>
          <small>Reported by</small>
          <b>{{ $report->user->name ?? 'Removed user' }}</b>
          @if($report->user)
            <em>{{ $report->user->roleLabel() }}</em>
          @endif
        </div>
      </div>

      <div class="info-row">
        <span class="info-icon">🕒</span>
        <div>
          <small>Submitted</small>
          <b>{{ $report->created_at->format('M j, Y') }}</b>
          <em>{{ $report->created_at->format('g:i A') }}</em>
        </div>
      </div>
    </div>

    @if($report->description)
      <div class="report-note">
        <small>📝 Problem Description (written by the reporter)</small>
        <p>{{ $report->description }}</p>
      </div>
    @endif

    <div class="photo-strip">
      @if($report->photo_path)
        <div>
          <small>Reporter's photo</small>
          <a href="{{ asset($report->photo_path) }}">
            <img class="photo" src="{{ asset($report->photo_path) }}" alt="Original report photo">
          </a>
        </div>
      @endif

      @if($report->before_photo && $report->after_photo)
        <div>
          <small>Collector: before</small>
          <a href="{{ asset($report->before_photo) }}">
            <img class="photo" src="{{ asset($report->before_photo) }}" alt="Before photo">
          </a>
        </div>
        <div>
          <small>Collector: after</small>
          <a href="{{ asset($report->after_photo) }}">
            <img class="photo" src="{{ asset($report->after_photo) }}" alt="After photo">
          </a>
        </div>
      @endif
    </div>

    <div class="detail-grid detail-grid-three">
      <div>
        <small>🧑‍🔧 Assigned Collector</small>
        @if($report->collector)
          {{ $report->collector->name }}
        @else
          Not assigned yet
        @endif
      </div>
      <div>
        <small>🚚 Assigned Truck</small>
        @if($report->truck)
          {{ $report->truck->label }}
        @else
          None
        @endif
      </div>
      <div>
        <small>📅 Target Completion Date</small>
        @if($report->target_date)
          {{ $report->target_date->format('Y-m-d') }}
        @else
          —
        @endif
      </div>
    </div>

    <div
      @if($currentFeedback === 'Not Resolved')
        class="cgso-feedback-box cgso-feedback-bad"
      @elseif($currentFeedback === 'Resolved')
        class="cgso-feedback-box cgso-feedback-good"
      @else
        class="cgso-feedback-box"
      @endif
    >
      <div class="cgso-feedback-head">
        <div class="cgso-feedback-title">
          <b>💬 Resident Feedback</b>
          @if($currentFeedback === 'Not Resolved')
            <span class="badge badge-NotResolved">✕ Not Resolved</span>
          @elseif($currentFeedback === 'Resolved')
            <span class="badge badge-Resolved">✓ Resolved</span>
          @else
            <span class="subtitle">No feedback yet</span>
          @endif
        </div>

        @if($report->current_rating)
          <div class="cgso-feedback-rating">
            <span class="star-display">{{ $report->starsText() }}</span>
            <b>{{ $report->current_rating }}/5</b>
          </div>
        @endif
      </div>

      @if($report->current_comment)
        <div class="cgso-feedback-quote">
          <div class="cgso-feedback-meta">
            <span>{{ $report->user->name ?? 'Resident' }}</span>
            @if($report->feedback_at)
              <span>· {{ $report->feedback_at->format('M j, Y g:i A') }}</span>
            @endif
          </div>
          "{{ $report->current_comment }}"
        </div>
      @endif
    </div>

    @php
      $approvalRemark = null;
      if ($report->latestApproval && $report->latestApproval->remarks) {
          $approvalRemark = $report->latestApproval->remarks;
      }
    @endphp
    @if($approvalRemark && ($report->status === 'Resolved' || $report->status === 'Closed'))
      <div class="cgso-approval-note">
        <b>📋 CGSO Approval Note:</b> "{{ $approvalRemark }}"
      </div>
    @endif

    @if($report->instructions)
      <p>
        <small class="subtitle">Instructions</small><br>
        {{ $report->instructions }}
      </p>
    @endif

    @if($report->needs_collector)
      <div class="notice-box">
        This older report has no responsible collector. Assign one below so the work can continue.
      </div>
    @endif

    @if($report->rejection_reason && $report->status === 'Reopened')
      <div class="alert bad">
        <b>Reopened / rejected because:</b> {{ $report->rejection_reason }}
      </div>
    @endif

    {{-- Assign or reassign the responsible collector --}}
    @if($canAssign)
      <hr class="divider">
      <form method="POST" action="{{ route('cgso.reports.assign', $report) }}">
        @csrf
        <input type="hidden" name="_form" value="assign{{ $report->id }}">
        <h3>
          @if($report->collector)
            Reassign Collector
          @else
            Assign Collector
          @endif
        </h3>

        <div class="field">
          <label for="collector-{{ $report->id }}">Assign Truck &amp; Crew</label>
          <select id="collector-{{ $report->id }}" name="collector_id" required>
            <option value="">— Select truck &amp; crew —</option>
            @foreach($collectors as $collector)
              @php
                $isMainMaint = $collector->truck
                  && $collector->truck->status === 'Maintenance'
                  && $selectedCollector != $collector->id;
              @endphp
              <option
                value="{{ $collector->id }}"
                @selected($selectedCollector == $collector->id)
                @disabled($isMainMaint)
              >
                {{ $collectorOptions[$collector->id] }}
              </option>
            @endforeach
          </select>
          <small class="subtitle">
            Select the truck and crew lead responsible for this report.
            Their available truck is linked automatically.
          </small>
        </div>

        <div class="two-columns">
          <div class="field">
            <label for="target-{{ $report->id }}">Target Completion Date (optional)</label>
            <input
              type="date"
              id="target-{{ $report->id }}"
              name="target_date"
              value="{{ $targetDate }}"
            >
          </div>

          <div class="field">
            <label for="instructions-{{ $report->id }}">Instructions (optional)</label>
            <input
              type="text"
              id="instructions-{{ $report->id }}"
              name="instructions"
              maxlength="500"
              value="{{ $instructions }}"
              placeholder="Anything the collector should know"
            >
          </div>
        </div>

        @if($report->collector)
          <div class="field">
            <label for="reason-{{ $report->id }}">Reason for changing the collector</label>
            <input
              type="text"
              id="reason-{{ $report->id }}"
              name="reason"
              maxlength="255"
              value="{{ $reasonValue }}"
              placeholder="Required only when you choose a different collector"
            >
          </div>
        @endif

        <div class="cell-right">
          <button class="button primary" type="submit">
            @if($report->collector)
              Save Reassignment
            @else
              Assign Collector
            @endif
          </button>
        </div>
      </form>
    @endif

    {{-- Collector notes about the cleanup (the photos are shown at the top) --}}
    @if($report->before_photo && $report->after_photo)
      @if($report->submitted_at)
        <p class="subtitle no-top-margin">
          Cleanup submitted {{ $report->submitted_at->format('Y-m-d g:i A') }}
        </p>
      @endif
      @if($report->collector_remarks)
        <p>
          <small class="subtitle">Collector remarks</small><br>
          {{ $report->collector_remarks }}
        </p>
      @endif
    @endif

    {{-- Approve or reject the cleanup --}}
    @if($report->status === 'For Verification')
      <hr class="divider">
      <h3>Verify the Cleanup</h3>
      @if($currentFeedback === 'Not Resolved')
        <div class="notice-box">
          <b>Resident feedback:</b> The resident answered "Not Resolved" for this cleanup.
          Review the before/after photos carefully before approving.
        </div>
      @endif

      <div class="two-columns">
        <form method="POST" action="{{ route('cgso.reports.approve', $report) }}">
          @csrf
          <div class="field">
            <label for="approve-remarks-{{ $report->id }}">Remarks (optional)</label>
            <input
              type="text"
              id="approve-remarks-{{ $report->id }}"
              name="remarks"
              maxlength="500"
              value="{{ $approveRemarks }}"
              placeholder="Optional note for the collector"
            >
          </div>
          <button class="button primary" type="submit">✓ Approve Cleanup</button><br>
          <small class="subtitle">Confirm that the cleanup has been completed.</small>
        </form>

        <form method="POST" action="{{ route('cgso.reports.reject', $report) }}">
          @csrf
          <div class="field">
            <label for="reject-reason-{{ $report->id }}">Reason for rejection</label>
            <input
              type="text"
              id="reject-reason-{{ $report->id }}"
              name="rejection_reason"
              minlength="5"
              maxlength="255"
              placeholder="Example: Some sacks were left behind"
              value="{{ $rejectionValue }}"
              required
            >
          </div>
          <button class="button danger" type="submit">✕ Reject Cleanup</button><br>
          <small class="subtitle">Explain why additional cleanup is needed.</small>
        </form>
      </div>
    @endif

    @php
      $showUnreviewedFeedback = $report->status === 'For Verification'
        && $currentFeedback === 'Not Resolved'
        && ! $report->feedback_reviewed_at;
    @endphp
    {{-- Resident feedback "Not Resolved" review + Reopen --}}
    @if($showUnreviewedFeedback)
      <hr class="divider">
      <h3>Resident said: "Not Resolved"</h3>
      <form method="POST" action="{{ route('cgso.reports.feedback-review', $report) }}">
        @csrf
        <div class="field">
          <label for="followup-verify-{{ $report->id }}">Follow-up note</label>
          <input
            type="text"
            id="followup-verify-{{ $report->id }}"
            name="followup_note"
            maxlength="500"
            placeholder="Example: CGSO will inspect the area tomorrow"
            value="{{ $followupValue }}"
            required
          >
          <small class="subtitle">
            Write what the CGSO checked or decided. This marks the feedback as reviewed.
          </small>
        </div>
        <button class="button" type="submit">Mark Feedback as Reviewed</button>
      </form>
    @elseif($currentFeedback === 'Not Resolved' && $report->feedback_followup_note)
      <p class="subtitle">CGSO follow-up: {{ $report->feedback_followup_note }}</p>
    @endif

    @if($report->status === 'Resolved' || $report->status === 'Not Resolved')
      <hr class="divider">
      <h3>Follow-Up &amp; Reopen</h3>

      @if($currentFeedback === 'Not Resolved' && ! $report->feedback_reviewed_at)
        <div class="two-columns">
          <form method="POST" action="{{ route('cgso.reports.feedback-review', $report) }}">
            @csrf
            <div class="field">
              <label for="followup-resolved-{{ $report->id }}">Save follow-up note</label>
              <input
                type="text"
                id="followup-resolved-{{ $report->id }}"
                name="followup_note"
                maxlength="500"
                placeholder="Example: CGSO inspected and confirmed it is clean"
                value="{{ $followupValue }}"
                required
              >
              <small class="subtitle">Marks the resident feedback as reviewed without reopening.</small>
            </div>
            @if($report->status === 'Not Resolved')
              <label class="checkbox-row">
                <input type="checkbox" name="mark_resolved" value="1">
                <span>Also restore status to Resolved (confirmed clean on inspection)</span>
              </label>
            @endif
            <button class="button" type="submit">Mark Feedback as Reviewed</button>
          </form>

          <form method="POST" action="{{ route('cgso.reports.reopen', $report) }}">
            @csrf
            <div class="field">
              <label for="reopen-{{ $report->id }}">Or reopen for another cleanup</label>
              <input
                type="text"
                id="reopen-{{ $report->id }}"
                name="reopen_reason"
                minlength="5"
                maxlength="255"
                placeholder="Example: The garbage is still on the roadside"
                value="{{ $reopenValue }}"
                required
              >
              <small class="subtitle">Sends the assigned collector back to clean again.</small>
            </div>
            <button class="button danger" type="submit">↺ Reopen Report</button>
          </form>
        </div>
      @else
        <form method="POST" action="{{ route('cgso.reports.reopen', $report) }}">
          @csrf
          <div class="field">
            <label for="reopen-{{ $report->id }}">Reason for reopening</label>
            <input
              type="text"
              id="reopen-{{ $report->id }}"
              name="reopen_reason"
              minlength="5"
              maxlength="255"
              placeholder="Example: The garbage is still on the roadside"
              value="{{ $reopenValue }}"
              required
            >
            <small class="subtitle">
              Use this when the problem came back or was not solved.
              The collector will be asked to clean again.
            </small>
          </div>
          <button class="button danger" type="submit">↺ Reopen Report</button>
        </form>
      @endif
    @endif

    {{-- Unified Report History --}}
    <hr class="divider">
    <details class="history">
      <summary>Report History</summary>
      @include('partials.timeline')

      @php
        $photoReviews = [];
        foreach ($report->reviews as $review) {
            if ($review->before_photo && $review->after_photo) {
                $photoReviews[] = $review;
            }
        }
      @endphp

      @if(count($photoReviews) > 0)
        <div class="timeline">
          @foreach($photoReviews as $review)
            <div>
              {{ $review->created_at->format('Y-m-d g:i A') }}
              — Cleanup photos:
              <a href="{{ asset($review->before_photo) }}" target="_blank" rel="noopener">Before</a> ·
              <a href="{{ asset($review->after_photo) }}" target="_blank" rel="noopener">After</a>
            </div>
          @endforeach
        </div>
      @endif
    </details>
  </div>
</div>

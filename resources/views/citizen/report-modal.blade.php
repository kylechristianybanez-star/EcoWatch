@php
  $modalIsOpen = (request()->query('open') == $report->id || session('open') == $report->id);
  $canSendFeedback = $report->user_id === auth()->id()
      && ($report->status === 'For Verification'
          || $report->status === 'Resolved'
          || $report->status === 'Not Resolved');
@endphp

<div
  @if($modalIsOpen)
    class="modal-bg open"
  @else
    class="modal-bg"
  @endif
  id="rep{{ $report->id }}"
>
  <div class="modal wide">
    <button class="close" data-close type="button" aria-label="Close">&times;</button>
    <h2>{{ $report->code }} — {{ $report->category }}</h2>
    <p><span class="badge {{ $report->badge_class }}">{{ $report->status }}</span></p>

    <div class="info-card">
      <div class="info-row">
        <span class="info-icon">📍</span>
        <div>
          <small>Location</small>
          <b>{{ $report->location_text }}</b>
          <em>{{ $report->barangay->name ?? 'Unknown barangay' }}</em>
        </div>
      </div>

      <div class="info-row">
        <span class="info-icon">👤</span>
        <div>
          <small>Reported by</small>
          <b>
            @if($report->user_id === auth()->id())
              You
            @elseif($report->user)
              {{ $report->user->name }}
            @else
              Removed user
            @endif
          </b>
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
          <small>
            @if($report->user_id === auth()->id())
              Your submitted photo
            @else
              Reporter's photo
            @endif
          </small>
          <a href="{{ asset($report->photo_path) }}">
            <img class="photo" src="{{ asset($report->photo_path) }}" alt="Report photo">
          </a>
        </div>
      @endif
    </div>

    @if($report->collector)
      <div class="detail-grid">
        <div>
          <small>🧑‍🔧 Assigned Collector</small>{{ $report->collector->name }}
        </div>
      </div>
    @endif

    @if($report->status === 'Reopened')
      <div class="alert bad">
        <b>This report was reopened.</b><br>
        Reason: {{ $report->rejection_reason }}<br>
        The collector will do the cleanup again and submit it for verification.
      </div>
    @endif

    <b>Report Progress</b>
    @include('partials.timeline')

    @if(in_array($report->status, ['Resolved', 'Closed', 'Not Resolved']))
      <div class="alert ok verification-result">
        <b>Cleanup verified by the CGSO.</b>
        This report was resolved
        @if($report->verified_at)
          on {{ $report->verified_at->format('Y-m-d') }}.
        @else
          .
        @endif
      </div>

      @if($report->before_photo && $report->after_photo)
        <b>Before / After (uploaded by the collector)</b>
        <div class="photo-strip">
          <div>
            <small>Before</small>
            <a href="{{ asset($report->before_photo) }}">
              <img class="photo" src="{{ asset($report->before_photo) }}" alt="before">
            </a>
          </div>
          <div>
            <small>After</small>
            <a href="{{ asset($report->after_photo) }}">
              <img class="photo" src="{{ asset($report->after_photo) }}" alt="after">
            </a>
          </div>
        </div>
      @endif
    @endif

    @if($report->status === 'For Verification')
      <div class="alert ok verification-result">
        The collector finished the cleanup. The CGSO Administrator is now verifying it.
      </div>
    @endif

    @if($report->status === 'Not Resolved')
      <div class="alert bad verification-result">
        <b>Not Resolved.</b> The CGSO Administrator will review this report and may send the
        collector back.
      </div>
    @endif

    @if($report->status === 'Closed')
      <div class="alert ok verification-result">
        <b>This report is closed.</b> Thank you!
      </div>
    @endif

    {{-- After CGSO approves (Resolved), a "Yes" closes the report. --}}
    @if($canSendFeedback)
      <div
        @if($report->current_feedback === 'Not Resolved')
          class="feedback-card feedback-bad"
        @elseif($report->current_feedback === 'Resolved')
          class="feedback-card feedback-good"
        @else
          class="feedback-card"
        @endif
      >
        <div class="feedback-title">
          <span class="feedback-icon">💬</span>
          <div>
            <b>Has your reported garbage problem been resolved?</b>
            @if($report->status === 'For Verification')
              <small>
                Your answer is sent to the CGSO Administrator as feedback while they verify the
                cleanup.
              </small>
            @else
              <small>
                Click "Yes" to close this report, or "No" to mark it red as "Not Resolved" so the
                CGSO Administrator can review it.
              </small>
            @endif
          </div>
        </div>

        @if($report->current_feedback)
          <div class="feedback-answer">
            <span>Your answer for this cleanup</span>
            <b
              @if($report->current_feedback === 'Not Resolved')
                class="feedback-chip chip-bad"
              @else
                class="feedback-chip chip-good"
              @endif
            >
              @if($report->current_feedback === 'Not Resolved')
                ✕
              @else
                ✓
              @endif
              {{ $report->current_feedback }}
            </b>
          </div>

          @if($report->current_rating || $report->current_comment)
            <div class="feedback-followup">
              @if($report->current_rating)
                <div>
                  <span class="star-display">{{ $report->starsText() }}</span>
                  <b>{{ $report->current_rating }}/5</b>
                </div>
              @endif
              @if($report->current_comment)
                <div>"{{ $report->current_comment }}"</div>
              @endif
            </div>
          @endif

          @if($report->feedback_followup_note)
            <div class="feedback-followup">
              <small>📋 CGSO follow-up</small>{{ $report->feedback_followup_note }}
            </div>
          @elseif($report->current_feedback === 'Not Resolved')
            <div class="feedback-followup">
              <small>⏳ Waiting</small>The CGSO Administrator has not written a follow-up yet.
            </div>
          @endif
        @endif

        <form
          method="POST"
          action="{{ route(auth()->user()->role . '.reports.feedback', $report) }}"
        >
          @csrf
          @php
            $hasFeedbackErrors = session('open') == $report->id
                && ($errors->has('feedback_rating') || $errors->has('feedback_comment'));
            $selectedStar = (int) $report->current_rating;
            $commentInputValue = $report->current_comment ?? '';
            if (session('open') == $report->id) {
                $selectedStar = (int) old('feedback_rating', $report->current_rating);
                $commentInputValue = old_text('feedback_comment', $commentInputValue);
            }
          @endphp

          @if($hasFeedbackErrors)
            <div class="alert bad">
              @if($errors->has('feedback_rating'))
                <div>{{ $errors->first('feedback_rating') }}</div>
              @endif
              @if($errors->has('feedback_comment'))
                <div>{{ $errors->first('feedback_comment') }}</div>
              @endif
            </div>
          @endif

          <div class="field">
            <label>
              Rate the cleanup service (1 to 5 stars) <span class="required-mark">*</span>
            </label>
            <div class="star-picker">
              @for($star = 5; $star >= 1; $star--)
                <input
                  type="radio"
                  id="star-{{ $report->id }}-{{ $star }}"
                  name="feedback_rating"
                  value="{{ $star }}"
                  required
                  @checked($selectedStar === $star)
                >
                <label
                  for="star-{{ $report->id }}-{{ $star }}"
                  title="{{ $star }} star(s)"
                >
                  ★
                </label>
              @endfor
            </div>
          </div>

          <div class="field">
            <label for="feedback-comment-{{ $report->id }}">
              Comments <span class="required-mark">*</span>
            </label>
            <textarea
              id="feedback-comment-{{ $report->id }}"
              name="feedback_comment"
              class="feedback-textarea"
              rows="2"
              minlength="3"
              maxlength="500"
              placeholder="Write your feedback or comment about the cleanup..."
              required
            >{{ $commentInputValue }}</textarea>
          </div>

          <div class="button-row">
            <button class="button primary small" type="submit" name="resolved" value="yes">
              ✓ Yes, it is resolved
            </button>
            <button class="button danger small" type="submit" name="resolved" value="no">
              ✕ No, Still Not Resolved
            </button>
          </div>
        </form>
      </div>
    @elseif($report->status === 'Closed' && ($report->current_feedback || $report->current_rating || $report->current_comment))
      @php
        $isOwnReport = ($report->user_id === auth()->id());
      @endphp
      <div class="feedback-card feedback-good">
        <div class="feedback-title">
          <span class="feedback-icon">💬</span>
          <div>
            @if($isOwnReport)
              <b>Your Cleanup Feedback</b>
              <small>This report is closed. Thank you for rating our service.</small>
            @else
              <b>Reporter's Cleanup Feedback</b>
              <small>This report is closed.</small>
            @endif
          </div>
        </div>
        @if($report->current_rating)
          <div class="feedback-answer">
            <span>Rating</span>
            <span>
              <span class="star-display">{{ $report->starsText() }}</span>
              <b>{{ $report->current_rating }}/5</b>
            </span>
          </div>
        @endif
        @if($report->current_comment)
          <div class="feedback-followup">
            <small>Comment</small>"{{ $report->current_comment }}"
          </div>
        @endif
      </div>
    @endif
  </div>
</div>

@extends('layouts.app')

@section('title', 'Edit Report ' . $report->code)

@section('content')
  <div class="container narrow">
    <h1>Edit Report {{ $report->code }}</h1>
    <p class="subtitle">
      You can update details while this report is still Pending before CGSO assigns a collector.
    </p>

    @include('partials.flash')

    <form
      class="card"
      method="POST"
      action="{{ route($role . '.reports.update', $report) }}"
      enctype="multipart/form-data"
    >
      @csrf
      @method('PUT')

      <div class="two-columns">
        <div class="field">
          <label>Category</label>
          @php
            $selectedCategory = old_text('category', $report->category);
          @endphp
          <select name="category" required>
            <option value="">Select category</option>
            @foreach(\App\Models\Report::CATEGORIES as $category)
              <option @selected($selectedCategory === $category)>{{ $category }}</option>
            @endforeach
          </select>
        </div>

        <div class="field">
          <label>Barangay</label>
          @if($role === 'official' && auth()->user()->barangay)
            <input
              type="text"
              value="{{ auth()->user()->barangay->name }}"
              readonly
              disabled
            >
            <input type="hidden" name="barangay_id" value="{{ auth()->user()->barangay_id }}">
            <small class="subtitle">Automatically set to your assigned barangay.</small>
          @else
            @php
              $selectedBarangay = old_text('barangay_id', $report->barangay_id);
            @endphp
            <select name="barangay_id" required>
              <option value="">Select barangay</option>
              @foreach($barangays as $barangay)
                <option
                  value="{{ $barangay->id }}"
                  @selected($selectedBarangay == $barangay->id)
                >
                  {{ $barangay->name }}
                </option>
              @endforeach
            </select>
          @endif
        </div>
      </div>

      <div class="field">
        <label>Specific Location (street / landmark)</label>
        <input
          type="text"
          name="location_text"
          value="{{ old_text('location_text', $report->location_text) }}"
          placeholder="e.g. Corner of Rizal St. and Luna St."
          required
        >
      </div>

      <div class="field">
        <label>Description</label>
        <textarea
          name="description"
          rows="3"
          placeholder="Describe the problem..."
        >{{ old_text('description', $report->description) }}</textarea>
      </div>

      <div class="field">
        <label>Photo of the Waste (leave empty to keep current photo)</label>
        <input type="file" name="photo" accept="image/jpeg,image/png,image/webp">
        <small class="subtitle">
          Optional replacement (JPG, PNG or WEBP, up to 5 MB).
        </small>
      </div>

      <div class="field">
        <div class="label-row">
          <label>Map Location <span class="required-mark">*</span></label>
          <button class="button small" type="button" id="loc">◇ Use My Current Location</button>
        </div>
        <small class="subtitle">
          Click or tap the map to adjust the pinned waste location.
        </small>
        <div id="map" class="map map-spaced"></div>
        @php
          $pinLat = old_text('lat', $report->lat);
          $pinLng = old_text('lng', $report->lng);
        @endphp
        <input type="hidden" name="lat" id="lat" value="{{ $pinLat }}">
        <input type="hidden" name="lng" id="lng" value="{{ $pinLng }}">
      </div>

      <div class="button-row">
        <button class="button primary" id="submit" type="submit">Save Changes</button>
        <a class="button" href="{{ route($role . '.reports') }}">Cancel</a>
      </div>
      <span class="subtitle" id="hint">Location selected.</span>
    </form>
  </div>

  @php
    $mapPinData = ['lat' => $pinLat, 'lng' => $pinLng];
  @endphp
  <script type="application/json" id="page-data">
    @json($mapPinData)
  </script>
@endsection

@push('scripts')
  <script src="{{ asset('js/report-form.js') }}"></script>
@endpush

<footer class="footer">
  <div class="content-inner">
    <div>
      <div class="brand footer-brand">
        <img src="{{ asset('img/logo.png') }}" alt="" width="34">
        <span>
          <b>EcoWatch</b>
          <small>Surigao City · Community Service Portal</small>
        </span>
      </div>
      <p class="footer-about">
        A web-based garbage collection monitoring and reporting system managed by the City General
        Services Office (CGSO).
      </p>
    </div>

    <div>
      <h4>QUICK LINKS</h4>
      <a href="{{ route('schedule') }}">Collection Schedule</a>
      <a href="{{ route('trucks-routes') }}">Truck &amp; Routes</a>
      <a href="{{ route('announcements') }}">Announcements</a>
      <a href="{{ route('login') }}">Resident Login</a>
    </div>

    <div>
      <h4>ABOUT THIS PROJECT</h4>
      <span class="footer-item">Capstone project</span>
      <span class="footer-item">Laravel, MySQL, Blade</span>
      <span class="footer-item">Surigao City, Philippines</span>
    </div>
  </div>

  <div class="copy">
    EcoWatch — Student Capstone Project. Not affiliated with the City Government of Surigao.
  </div>
</footer>

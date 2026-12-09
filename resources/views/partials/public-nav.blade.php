<a
  href="{{ route('home') }}"
  @if(request()->routeIs('home'))
    class="active"
  @endif
>
  Home
</a>
<a
  href="{{ route('schedule') }}"
  @if(request()->routeIs('schedule'))
    class="active"
  @endif
>
  Schedule
</a>
<a
  href="{{ route('trucks-routes') }}"
  @if(request()->routeIs('trucks-routes'))
    class="active"
  @endif
>
  Collection Routes
</a>
<a
  href="{{ route('announcements') }}"
  @if(request()->routeIs('announcements'))
    class="active"
  @endif
>
  Announcements
</a>

<form method="POST" action="{{ route('logout') }}" class="inline-form">
  @csrf
  <button class="button small light" type="submit">Logout</button>
</form>

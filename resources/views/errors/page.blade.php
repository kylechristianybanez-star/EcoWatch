@extends('layouts.base')

@section('title', $heading)

@section('body')
  <div class="error-page">
    <div class="error-card">
      <div class="error-code">{{ $code }}</div>
      <h1>{{ $heading }}</h1>
      <p>{{ $message }}</p>

      @auth
        <p class="error-user">
          You are logged in as <b>{{ auth()->user()->name }}</b> ({{ auth()->user()->roleLabel() }}).
        </p>
      @endauth

      <div class="error-buttons">
        <a class="button" href="{{ route('home') }}" data-back>&larr; Go Back</a>
        @auth
          <a class="button primary" href="{{ auth()->user()->homeRoute() }}">Go to my dashboard</a>
          <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button class="button" type="submit">Log out</button>
          </form>
        @else
          <a class="button primary" href="{{ route('login') }}">Log in</a>
        @endauth
      </div>
    </div>
  </div>
@endsection

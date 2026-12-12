<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title', 'Dashboard') - {{ config('app.name') }}</title>
<link rel="stylesheet" href="{{ asset('css/app.css') }}">
<link rel="icon" type="image/png" href="{{ asset('img/1wan-screenflash-icon-64.png') }}">
</head>
<body>
@php($me = auth()->user())
<div class="shell">
  <header class="sidebar" id="sidebar">
    <a class="brand" href="{{ route('dashboard') }}" aria-label="{{ config('app.name') }}"><img src="{{ asset('img/logo.png') }}" alt="1WAN" height="120"></a>
    <button type="button" class="menu-toggle" id="menu-toggle" aria-controls="sidebar-nav" aria-expanded="false">Menu</button>
    <nav aria-label="Main">
      <ul class="nav" id="sidebar-nav">
        <li><a href="{{ route('dashboard') }}" @if(request()->routeIs('dashboard')) aria-current="page" @endif>Dashboard</a></li>
        <li><a href="{{ route('files.index') }}" @if(request()->routeIs('files.*')) aria-current="page" @endif>Files</a></li>
        <li><a href="{{ route('playlists.index', 'loopback') }}" @if(request()->routeIs('playlists.index') && request()->route('kind') === 'loopback') aria-current="page" @endif>Loopback playlists</a></li>
        <li><a href="{{ route('playlists.index', 'advertising') }}" @if(request()->routeIs('playlists.index') && request()->route('kind') === 'advertising') aria-current="page" @endif>Advertising playlists</a></li>
        <li><a href="{{ route('apps.index') }}" @if(request()->routeIs('apps.*')) aria-current="page" @endif>Apps</a></li>
        @if($me->hasPermission('devices.view'))
        <li><a href="{{ route('devices.index') }}" @if(request()->routeIs('devices.*')) aria-current="page" @endif>Devices</a></li>
        @endif
        <li><a href="{{ route('player.show') }}" @if(request()->routeIs('player.*')) aria-current="page" @endif>Player app</a></li>
        <li><a href="{{ route('broadcasts.index') }}" @if(request()->routeIs('broadcasts.*')) aria-current="page" @endif>Broadcasts</a></li>
        @if($me->isAdmin())
        <li><a href="{{ route('users.index') }}" @if(request()->routeIs('users.*')) aria-current="page" @endif>Users</a></li>
        @endif
      </ul>
      <ul class="nav-foot">
        <li class="nav-user">{{ $me->name }}</li>
        <li><a href="{{ route('profile') }}" @if(request()->routeIs('profile*')) aria-current="page" @endif>Profile</a></li>
        <li>
          <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit">Sign out</button></form>
        </li>
      </ul>
    </nav>
  </header>
  <main class="main" id="main">
    @include('partials.flash')
    @yield('content')
  </main>
</div>
<script src="{{ asset('js/app.js') }}" defer></script>
@stack('scripts')
</body>
</html>

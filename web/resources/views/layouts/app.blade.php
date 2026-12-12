<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title', 'Dashboard') - {{ config('app.name') }}</title>
<link rel="stylesheet" href="{{ \App\Support\Assets::url('css/app.css') }}">
<link rel="icon" type="image/png" href="{{ asset('img/1wan-screenflash-icon-64.png') }}">
</head>
<body>
@php
  $me = auth()->user();
  $icons = [
    'dashboard' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>',
    'files' => '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
    'loopback' => '<path d="M17 2l4 4-4 4"/><path d="M3 11V9a3 3 0 0 1 3-3h15"/><path d="M7 22l-4-4 4-4"/><path d="M21 13v2a3 3 0 0 1-3 3H3"/>',
    'advertising' => '<path d="M3 11v2a1 1 0 0 0 1 1h3l7 4V6L7 10H4a1 1 0 0 0-1 1z"/><path d="M17.5 9a4 4 0 0 1 0 6"/>',
    'apps' => '<rect x="3" y="3" width="8" height="8"/><rect x="13" y="3" width="8" height="8"/><rect x="3" y="13" width="8" height="8"/><path d="M17 13v8M13 17h8"/>',
    'devices' => '<rect x="2" y="4" width="20" height="13" rx="1"/><path d="M8 21h8M12 17v4"/>',
    'broadcasts' => '<circle cx="12" cy="12" r="2"/><path d="M16.2 7.8a6 6 0 0 1 0 8.4M7.8 16.2a6 6 0 0 1 0-8.4M19.1 4.9a10 10 0 0 1 0 14.2M4.9 19.1a10 10 0 0 1 0-14.2"/>',
    'player' => '<path d="M12 3v12M7 10l5 5 5-5M4 21h16"/>',
    'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
    'update' => '<path d="M21 12a9 9 0 1 1-3-6.7"/><path d="M21 3v6h-6"/>',
    'profile' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
    'signout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
  ];
  $icon = fn (string $name) => new \Illuminate\Support\HtmlString('<svg class="nav-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'.$icons[$name].'</svg>');
  $words = preg_split('/\s+/', trim($me->name)) ?: [];
  $initials = mb_strtoupper(count($words) > 1 ? mb_substr($words[0], 0, 1).mb_substr(end($words), 0, 1) : mb_substr($words[0] ?? '?', 0, 2));
  $roleLabel = $me->isAdmin() ? 'Administrator' : ($me->isOwner() ? 'Owner' : 'Member');
  $kind = request()->route('kind');
@endphp
<div class="shell">
  <header class="sidebar" id="sidebar">
    <a class="brand" href="{{ route('dashboard') }}" aria-label="{{ config('app.name') }}"><img src="{{ asset('img/logo.png') }}" alt="1WAN" height="120"></a>
    <button type="button" class="menu-toggle" id="menu-toggle" aria-controls="sidebar-nav" aria-expanded="false">Menu</button>
    <nav aria-label="Main">
      <ul class="nav" id="sidebar-nav">
        <li class="nav-group"><span class="nav-label">Overview</span>
          <ul>
            <li><a href="{{ route('dashboard') }}" @if(request()->routeIs('dashboard')) aria-current="page" @endif>{{ $icon('dashboard') }}<span>Dashboard</span></a></li>
          </ul>
        </li>
        <li class="nav-group"><span class="nav-label">Content</span>
          <ul>
            <li><a href="{{ route('files.index') }}" @if(request()->routeIs('files.*')) aria-current="page" @endif>{{ $icon('files') }}<span>Files</span></a></li>
            <li><a href="{{ route('playlists.index', 'loopback') }}" @if(request()->routeIs('playlists.index') && $kind === 'loopback') aria-current="page" @endif>{{ $icon('loopback') }}<span>Loopback playlists</span></a></li>
            <li><a href="{{ route('playlists.index', 'advertising') }}" @if(request()->routeIs('playlists.index') && $kind === 'advertising') aria-current="page" @endif>{{ $icon('advertising') }}<span>Advertising playlists</span></a></li>
            <li><a href="{{ route('apps.index') }}" @if(request()->routeIs('apps.*')) aria-current="page" @endif>{{ $icon('apps') }}<span>Apps</span></a></li>
          </ul>
        </li>
        <li class="nav-group"><span class="nav-label">Screens</span>
          <ul>
            @if($me->hasPermission('devices.view'))
            <li><a href="{{ route('devices.index') }}" @if(request()->routeIs('devices.*')) aria-current="page" @endif>{{ $icon('devices') }}<span>Devices</span></a></li>
            @endif
            <li><a href="{{ route('broadcasts.index') }}" @if(request()->routeIs('broadcasts.*')) aria-current="page" @endif>{{ $icon('broadcasts') }}<span>Broadcasts</span></a></li>
            <li><a href="{{ route('player.show') }}" @if(request()->routeIs('player.*')) aria-current="page" @endif>{{ $icon('player') }}<span>Player app</span></a></li>
          </ul>
        </li>
        @if($me->isAdmin())
        <li class="nav-group"><span class="nav-label">Admin</span>
          <ul>
            <li><a href="{{ route('users.index') }}" @if(request()->routeIs('users.*')) aria-current="page" @endif>{{ $icon('users') }}<span>Users</span></a></li>
            <li><a href="{{ route('system-update.index') }}" @if(request()->routeIs('system-update.*')) aria-current="page" @endif>{{ $icon('update') }}<span>System update</span></a></li>
          </ul>
        </li>
        @endif
      </ul>
      <ul class="nav-foot">
        <li class="nav-user"><span class="avatar" aria-hidden="true">{{ $initials }}</span><span class="nav-who"><span class="nav-name">{{ $me->name }}</span><span class="nav-role">{{ $roleLabel }} &middot; v{{ config('signage.version') }}</span></span></li>
        <li><a href="{{ route('profile') }}" @if(request()->routeIs('profile*')) aria-current="page" @endif>{{ $icon('profile') }}<span>Profile</span></a></li>
        <li>
          <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit">{{ $icon('signout') }}<span>Sign out</span></button></form>
        </li>
      </ul>
    </nav>
  </header>
  <main class="main" id="main">
    @include('partials.flash')
    @yield('content')
  </main>
</div>
<script src="{{ \App\Support\Assets::url('js/app.js') }}" defer></script>
@stack('scripts')
</body>
</html>

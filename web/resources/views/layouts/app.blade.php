<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title', 'Dashboard') - {{ config('app.name') }}</title>
<link rel="preload" href="{{ asset('fonts/poppins/poppins-latin-400-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="{{ \App\Support\Assets::url('css/app.css') }}">
<script>try{if(localStorage.getItem('signage-nav')==='collapsed'){document.documentElement.classList.add('nav-collapsed');}}catch(e){}</script>
<link rel="icon" type="image/png" href="{{ asset('img/1wan-favicon-64.png') }}">
<link rel="apple-touch-icon" href="{{ asset('img/1wan-touch-256.png') }}">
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
    'remote' => '<circle cx="12" cy="12" r="2.5"/><path d="M7.8 7.8a6 6 0 0 0 0 8.4M16.2 7.8a6 6 0 0 1 0 8.4M4.9 4.9a10 10 0 0 0 0 14.2M19.1 4.9a10 10 0 0 1 0 14.2"/>',
    'broadcasts' => '<circle cx="12" cy="12" r="2"/><path d="M16.2 7.8a6 6 0 0 1 0 8.4M7.8 16.2a6 6 0 0 1 0-8.4M19.1 4.9a10 10 0 0 1 0 14.2M4.9 19.1a10 10 0 0 1 0-14.2"/>',
    'player' => '<path d="M12 3v12M7 10l5 5 5-5M4 21h16"/>',
    'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
    'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
    'download' => '<path d="M12 3v12M7 10l5 5 5-5M4 21h16"/>',
    'help' => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.7.4-1 .9-1 1.7M12 17h.01"/>',
    'caret' => '<path d="M6 9l6 6 6-6"/>',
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
  <aside class="sidebar" id="sidebar">
    <a class="brand" href="{{ route('dashboard') }}" aria-label="{{ config('app.name') }}"><img src="{{ asset('img/1wan-logo-white.png') }}" alt="1WAN" width="112" height="73"></a>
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
            <li><a href="{{ route('remote.index') }}" @if(request()->routeIs('remote.*')) aria-current="page" @endif>{{ $icon('remote') }}<span>Remote</span></a></li>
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
      <p class="nav-version">Version {{ config('signage.version') }}</p>
    </nav>
  </aside>
  <div class="content">
    <header class="topbar">
      <button type="button" class="topbar-toggle" id="nav-toggle" aria-controls="sidebar" aria-expanded="true" aria-label="Show or hide the menu">{{ $icon('menu') }}</button>
      <div class="topbar-right">
        <a class="topbar-link" href="{{ route('player.show') }}">{{ $icon('download') }}<span>Download</span></a>
        <div class="account" id="account-menu">
          <button type="button" class="topbar-link account-btn" id="account-btn" aria-haspopup="true" aria-expanded="false" aria-controls="account-list"><span class="avatar" aria-hidden="true">{{ $initials }}</span><span class="account-name">{{ $me->name }}</span>{{ $icon('caret') }}</button>
          <ul class="account-list" id="account-list" hidden>
            <li class="account-who"><span class="nav-name">{{ $me->name }}</span><span class="nav-role">{{ $roleLabel }}</span></li>
            <li><a href="{{ route('profile') }}">{{ $icon('profile') }}<span>Profile</span></a></li>
            <li><form method="POST" action="{{ route('logout') }}">@csrf<button type="submit">{{ $icon('signout') }}<span>Sign out</span></button></form></li>
          </ul>
        </div>
        <a class="topbar-link" href="https://github.com/kevindb23/SmartPole#readme" target="_blank" rel="noopener noreferrer">{{ $icon('help') }}<span>Help</span></a>
      </div>
    </header>
    <nav class="titlebar" aria-label="Breadcrumb">
      @php
        $crumbTitle = trim($__env->yieldContent('title', 'Dashboard'));
        // Views may set $trail = [['Label', url|null], ...]; the last item is the current page. Dashboard is always added first.
        $items = isset($trail) && is_array($trail) && $trail ? $trail : ($crumbTitle === 'Dashboard' ? [] : [[$crumbTitle, null]]);
        $items = array_merge([['Dashboard', $items ? route('dashboard') : null]], $items);
      @endphp
      <ol class="breadcrumb">
        @foreach($items as $i => [$label, $url])
          @php($last = $loop->last)
          <li{!! $last ? ' aria-current="page"' : '' !!}>@if($i > 0)<x-icon name="chevron-right" class="crumb-sep"/>@endif{{ '' }}@if(! $last && $url)<a href="{{ $url }}" title="{{ $label }}">{{ $label }}</a>@else<span class="crumb-text" title="{{ $label }}">{{ $label }}</span>@endif</li>
        @endforeach
      </ol>
    </nav>
    <main class="main" id="main">
      @include('partials.flash')
      @yield('content')
    </main>
  </div>
</div>
<script src="{{ \App\Support\Assets::url('js/app.js') }}" defer></script>
@stack('scripts')
</body>
</html>

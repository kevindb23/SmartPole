<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title') - {{ config('app.name') }}</title>
<link rel="preload" href="{{ asset('fonts/poppins/poppins-latin-400-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="{{ \App\Support\Assets::url('css/app.css') }}">
<link rel="icon" type="image/png" href="{{ asset('img/1wan-favicon-64.png') }}">
<link rel="apple-touch-icon" href="{{ asset('img/1wan-touch-256.png') }}">
</head>
<body>
<main class="guest">
  <div class="box">
    <div class="guest-brand"><img class="guest-logo" src="{{ asset('img/1wan-logo-white.png') }}" alt="1WAN" width="180" height="118"></div>
    @include('partials.flash')
    @yield('content')
  </div>
</main>
<script src="{{ \App\Support\Assets::url('js/app.js') }}" defer></script>
</body>
</html>

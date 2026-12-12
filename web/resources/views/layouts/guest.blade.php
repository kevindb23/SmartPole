<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title') - {{ config('app.name') }}</title>
<link rel="preload" href="{{ asset('fonts/poppins/poppins-latin-400-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="{{ \App\Support\Assets::url('css/app.css') }}">
<link rel="icon" type="image/png" href="{{ asset('img/1wan-screenflash-icon-64.png') }}">
</head>
<body>
<main class="guest">
  <div class="box">
    <img class="guest-logo" src="{{ asset('img/logo.png') }}" alt="1WAN" height="120">
    @include('partials.flash')
    @yield('content')
  </div>
</main>
<script src="{{ \App\Support\Assets::url('js/app.js') }}" defer></script>
</body>
</html>

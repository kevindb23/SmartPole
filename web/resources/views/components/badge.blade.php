@props(['status', 'label' => null])
@php
    $key = strtolower(trim(str_replace(['_', '-'], ' ', (string) $status)));
    // Positive: ok. Warning: warn. Negative: bad. Everything else (idle, pending, unknown) is neutral.
    $variants = [
        'active' => 'ok', 'verified' => 'ok', 'online' => 'ok', 'playing' => 'ok', 'successful' => 'ok', 'success' => 'ok', 'paired' => 'ok', 'up to date' => 'ok',
        'suspended' => 'warn', 'expired' => 'warn', 'stale' => 'warn', 'update available' => 'warn', 'no devices' => 'warn', 'in another broadcast' => 'warn',
        'offline' => 'bad', 'failed' => 'bad', 'error' => 'bad', 'blocked' => 'bad', 'could not check' => 'bad',
    ];
    $variant = $variants[$key] ?? ($label === null && str_ends_with($key, ' offline') ? 'bad' : 'neutral');
    $text = $label ?? ucfirst(trim(str_replace('_', ' ', (string) $status)));
    if ($key === 'not verified') { $variant = 'neutral'; }
    $classes = 'badge '.$variant.($key === 'online' ? ' live' : '');
@endphp
<span {{ $attributes->merge(['class' => $classes]) }}>{{ $text }}</span>

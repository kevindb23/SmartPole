@props(['name'])
@php
$paths = [
    'plus' => '<path d="M12 5v14M5 12h14"/>',
    'pencil' => '<path d="M4 20h4L19 9l-4-4L4 16v4zM13.5 6.5l4 4"/>',
    'trash' => '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
    'save' => '<path d="M5 4h11l3 3v13H5zM8 4v5h7V4M8 20v-6h8v6"/>',
    'upload' => '<path d="M12 16V4M7 9l5-5 5 5M4 20h16"/>',
    'download' => '<path d="M12 3v12M7 10l5 5 5-5M4 21h16"/>',
    'refresh' => '<path d="M20 11a8 8 0 0 0-14-4L4 9M4 4v5h5M4 13a8 8 0 0 0 14 4l2-2M20 20v-5h-5"/>',
    'check' => '<path d="M5 12l5 5 9-10"/>',
    'x' => '<path d="M6 6l12 12M18 6L6 18"/>',
    'play' => '<path d="M7 4l13 8-13 8z"/>',
    'stop' => '<rect x="6" y="6" width="12" height="12"/>',
    'send' => '<path d="M21 3L10 14M21 3l-7 18-4-7-7-4z"/>',
    'copy' => '<rect x="9" y="9" width="11" height="11"/><path d="M5 15V4h11"/>',
    'user-check' => '<circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-7 7-7s7 3 7 7M16 11l2 2 4-4"/>',
    'user-x' => '<circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-7 7-7s7 3 7 7M17 9l5 5M22 9l-5 5"/>',
    'arrow-left' => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
    'arrow-right' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
    'arrow-up' => '<path d="M12 19V5M6 11l6-6 6 6"/>',
    'arrow-down' => '<path d="M12 5v14M6 13l6 6 6-6"/>',
    'external-link' => '<path d="M14 4h6v6M20 4l-9 9M18 14v6H4V6h6"/>',
    'key' => '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M16 7l3 3"/>',
    'power' => '<path d="M12 3v9M6.5 6.5a8 8 0 1 0 11 0"/>',
    'search' => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/>',
    'login' => '<path d="M14 4h6v16h-6M3 12h12M10 7l5 5-5 5"/>',
    'logout' => '<path d="M10 4H4v16h6M9 12h12M16 7l5 5-5 5"/>',
    'list' => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
    'folder' => '<path d="M3 6h7l2 3h9v10H3z"/>',
    'folder-plus' => '<path d="M3 6h7l2 3h9v10H3zM12 12v4M10 14h4"/>',
];
@endphp
@if(isset($paths[$name]))<svg class="btn-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">{!! $paths[$name] !!}</svg>@endif

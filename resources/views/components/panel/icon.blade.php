@props(['name'])

<svg {{ $attributes->merge(['stroke-width' => '1.7']) }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    @switch($name)
        @case('resort')
            <rect x="4" y="3" width="16" height="18" rx="1.5"/>
            <path d="M9 8h.01M15 8h.01M9 12h.01M15 12h.01M10 21v-4h4v4"/>
            @break
        @case('branch')
            <path d="M3 21h18M5 21V7l8-4v18M19 21V11l-6-4"/>
            <path d="M9 9v.01M9 12v.01M9 15v.01M9 18v.01M16 14v.01M16 17v.01"/>
            @break
        @case('chevron-down')
            <path d="m6 9 6 6 6-6"/>
            @break
        @case('chevron-up')
            <path d="m6 15 6-6 6 6"/>
            @break
        @case('dashboard')
            <rect x="3" y="3" width="8" height="8" rx="1"/>
            <rect x="13" y="3" width="8" height="5" rx="1"/>
            <rect x="13" y="10" width="8" height="11" rx="1"/>
            <rect x="3" y="13" width="8" height="8" rx="1"/>
            @break
        @case('setup')
            <path d="M12 3v18M3 12h18"/>
            <rect x="4" y="4" width="16" height="16" rx="3"/>
            @break
        @case('rooms')
            <path d="M3 20v-9a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v9"/>
            <path d="M3 16h18M7 9V6a2 2 0 0 1 2-2h6a2 2 0 0 1 2 2v3"/>
            <path d="M3 20v1M21 20v1"/>
            @break
        @case('rates')
            <path d="M3 3v18h18"/>
            <path d="m7 14 4-4 3 3 6-7"/>
            @break
        @case('accounting')
            <rect x="5" y="3" width="14" height="18" rx="2"/>
            <path d="M8 7h8M8 11h.01M12 11h.01M16 11h.01M8 15h.01M12 15h.01M16 15v2M8 18h.01M12 18h.01"/>
            @break
        @case('reservations')
            <rect x="3" y="5" width="18" height="16" rx="2"/>
            <path d="M16 3v4M8 3v4M3 10h18M8 14h3M8 17h6"/>
            @break
        @case('guests')
            <circle cx="9" cy="8" r="3"/>
            <path d="M3 20v-1a6 6 0 0 1 12 0v1M16 5.2a3 3 0 0 1 0 5.6M18 14a5 5 0 0 1 3 4.6V20"/>
            @break
        @case('companies')
            <path d="M3 21h18M5 21V7l7-4 7 4v14M9 10h.01M15 10h.01M9 14h.01M15 14h.01M10 21v-4h4v4"/>
            @break
        @case('team')
            <path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
            <circle cx="10" cy="7" r="4"/>
            <path d="M20 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>
            @break
        @case('roles')
            <path d="M12 3 4 6v5c0 5 3.4 8.5 8 10 4.6-1.5 8-5 8-10V6l-8-3Z"/>
            <path d="m9 12 2 2 4-4"/>
            @break
        @case('settings')
            <circle cx="12" cy="12" r="3"/>
            <path d="m19.4 15 .1.1a2 2 0 0 1-2.8 2.8l-.1-.1a2 2 0 0 0-3.4 1.4v.3a2 2 0 0 1-4 0v-.2a2 2 0 0 0-3.4-1.4l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a2 2 0 0 0-1.4-3.4h-.3a2 2 0 0 1 0-4h.2a2 2 0 0 0 1.4-3.4l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a2 2 0 0 0 3.4-1.4v-.3a2 2 0 0 1 4 0v.2a2 2 0 0 0 3.4 1.4l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a2 2 0 0 0 1.4 3.4h.3a2 2 0 0 1 0 4h-.2a2 2 0 0 0-1.4 3.4Z"/>
            @break
        @case('activity')
            <path d="M3 12h4l3-8 4 16 3-8h4"/>
            @break
        @case('account')
            <circle cx="12" cy="8" r="4"/>
            <path d="M5 21a7 7 0 0 1 14 0"/>
            @break
        @case('logout')
            <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
            <path d="m16 17 5-5-5-5M21 12H9"/>
            @break
        @case('menu')
            <path d="M4 6h16M4 12h16M4 18h16"/>
            @break
        @case('messages')
            <rect x="3" y="5" width="18" height="14" rx="2"/>
            <path d="m3 7 9 6 9-6"/>
            @break
        @case('notifications')
            <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>
            <path d="M10 21h4"/>
            @break
        @case('moon')
            <path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>
            @break
        @case('sun')
            <circle cx="12" cy="12" r="4"/>
            <path d="M12 2v2M12 20v2M4.93 4.93l1.42 1.42m11.3 11.3 1.42 1.42M2 12h2m16 0h2M4.93 19.07l1.42-1.42m11.3-11.3 1.42-1.42"/>
            @break
        @default
            @php
                throw new \InvalidArgumentException("Unknown panel icon [{$name}].");
            @endphp
    @endswitch
</svg>

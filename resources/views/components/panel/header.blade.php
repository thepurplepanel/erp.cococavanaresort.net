<header id="header" class="!gap-2">
    <button
        class="btn nav-toggle !size-10 !p-0 lg:hidden"
        type="button"
        data-nav-toggle
        aria-controls="sidebar"
        aria-expanded="false"
        aria-label="Open navigation"
    >
        <x-panel.icon name="menu" class="size-5" />
    </button>
    <h1 class="app-header-title m-0 me-auto min-w-0 truncate text-base font-semibold">{{ $title ?? (request()->routeIs('dashboard') ? 'Dashboard' : config('app.name')) }}</h1>

    <details class="header-popover relative">
        <summary
            class="relative grid size-10 shrink-0 cursor-pointer place-items-center rounded-xl border border-border bg-surface text-ink transition hover:bg-app focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
            aria-label="Messages, {{ $unreadMessageCount }} unread"
            title="Messages"
        >
            <x-panel.icon name="messages" class="size-5" />
            @if ($unreadMessageCount > 0)
                <span class="absolute -right-1 -top-1 min-w-4 rounded-full bg-brand px-1 text-center text-[10px] font-bold leading-4 text-brand-foreground">{{ $unreadMessageCount > 9 ? '9+' : $unreadMessageCount }}</span>
            @endif
        </summary>
        <div class="header-popover-menu absolute right-0 top-[calc(100%+0.5rem)] z-50 w-80 max-w-[calc(100vw-2rem)] overflow-hidden rounded-xl border border-border bg-surface text-ink shadow-lg">
            <div class="flex items-center justify-between gap-3 border-b border-border px-4 py-3">
                <div>
                    <p class="text-sm font-semibold">Messages</p>
                    <p class="text-xs text-muted">{{ $unreadMessageCount }} unread</p>
                </div>
                <a class="text-xs font-semibold text-brand hover:underline" href="{{ route('messages') }}">Open inbox</a>
            </div>
            @forelse ($recentMessages as $message)
                <a class="flex min-w-0 flex-col gap-1 border-b border-border px-4 py-3 transition last:border-0 hover:bg-app" href="{{ route('messages') }}">
                    <span class="truncate text-sm font-medium">{{ $message['sender_name'] }}</span>
                    <span class="truncate text-xs text-muted">{{ $message['body_preview'] }}</span>
                    <time class="text-[11px] text-muted">{{ $message['created_at'] }}</time>
                </a>
            @empty
                <p class="px-4 py-5 text-sm text-muted">No messages in this branch yet.</p>
            @endforelse
        </div>
    </details>

    <details class="header-popover relative">
        <summary
            class="relative grid size-10 shrink-0 cursor-pointer place-items-center rounded-xl border border-border bg-surface text-ink transition hover:bg-app focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
            aria-label="Notifications, {{ $unreadNotificationCount }} unread"
            title="Notifications"
        >
            <x-panel.icon name="notifications" class="size-5" />
            @if ($unreadNotificationCount > 0)
                <span class="absolute -right-1 -top-1 min-w-4 rounded-full bg-brand px-1 text-center text-[10px] font-bold leading-4 text-brand-foreground">{{ $unreadNotificationCount > 9 ? '9+' : $unreadNotificationCount }}</span>
            @endif
        </summary>
        <div class="header-popover-menu absolute right-0 top-[calc(100%+0.5rem)] z-50 w-80 max-w-[calc(100vw-2rem)] overflow-hidden rounded-xl border border-border bg-surface text-ink shadow-lg">
            <div class="flex items-center justify-between gap-3 border-b border-border px-4 py-3">
                <div>
                    <p class="text-sm font-semibold">Notifications</p>
                    <p class="text-xs text-muted">{{ $unreadNotificationCount }} unread</p>
                </div>
                <a class="text-xs font-semibold text-brand hover:underline" href="{{ route('messages') }}">View messages</a>
            </div>
            @forelse ($recentNotifications as $notification)
                <form action="{{ route('notifications.open', $notification['id']) }}" method="POST">
                    @csrf
                    <button class="flex w-full min-w-0 flex-col gap-1 border-b border-border px-4 py-3 text-left transition last:border-0 hover:bg-app" type="submit">
                        <span class="truncate text-sm font-medium">{{ $notification['sender_name'] }}</span>
                        <span class="line-clamp-2 text-xs text-muted">{{ $notification['body_preview'] }}</span>
                        <time class="text-[11px] text-muted">{{ $notification['created_at'] }}</time>
                    </button>
                </form>
            @empty
                <p class="px-4 py-5 text-sm text-muted">You're all caught up.</p>
            @endforelse
        </div>
    </details>

    <button
        class="grid size-10 shrink-0 place-items-center rounded-xl border border-border bg-surface text-ink transition hover:bg-app focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
        type="button"
        data-theme-toggle
        aria-label="Toggle color theme"
        title="Toggle color theme"
    >
        <x-panel.icon name="moon" class="size-5" data-theme-icon="moon" />
        <x-panel.icon name="sun" class="size-5" data-theme-icon="sun" hidden />
    </button>

</header>

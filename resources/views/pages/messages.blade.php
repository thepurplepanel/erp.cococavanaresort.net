<?php

use App\Models\Branch;
use App\Models\Message;
use App\Models\User;
use App\Notifications\NewDirectMessageNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public int $activeContactId = 0;

    public string $body = '';

    public string $search = '';

    public string $branchName = '';

    public string $activeContactName = '';

    public string $activeContactInitial = '';

    public bool $showUnreadOnly = false;

    public bool $showThread = false;

    public bool $showDetails = false;

    /**
     * @var array<int, array{
     *     id: int,
     *     name: string,
     *     initial: string,
     *     last_message: string,
     *     last_message_at: string,
     *     sort_at: int,
     *     unread_count: int
     * }>
     */
    public array $contacts = [];

    /**
     * @var array<int, array{
     *     id: int,
     *     body: string,
     *     created_at: string,
     *     is_outgoing: bool,
     *     is_unread: bool
     * }>
     */
    public array $messages = [];

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $branch = $this->currentBranch($user);

        if ($branch instanceof Branch) {
            $this->refreshMessenger($user, $branch);
        }
    }

    public function selectContact(int $contactId): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $branch = $this->currentBranch($user);

        abort_unless($branch instanceof Branch, 403);

        $branch->users()
            ->whereKey($contactId)
            ->where('users.id', '!=', $user->id)
            ->firstOrFail();

        $this->activeContactId = $contactId;
        $this->showThread = true;
        $this->showDetails = false;
        $this->loadConversation($user, $branch, $contactId);
    }

    public function backToContacts(): void
    {
        $this->showThread = false;
        $this->showDetails = false;
    }

    public function toggleDetails(): void
    {
        $this->showDetails = ! $this->showDetails;
    }

    public function sendMessage(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $branch = $this->currentBranch($user);

        abort_unless($branch instanceof Branch, 403);

        $validated = $this->validate([
            'body' => ['required', 'string', 'max:5000', 'not_regex:/^\s*$/'],
        ]);

        $recipient = $branch->users()
            ->whereKey($this->activeContactId)
            ->where('users.id', '!=', $user->id)
            ->first();

        if (! $recipient instanceof User) {
            throw ValidationException::withMessages([
                'activeContactId' => 'Select a team member in the current branch.',
            ]);
        }

        DB::transaction(function () use ($branch, $user, $recipient, $validated): void {
            $message = $branch->messages()->create([
                'sender_id' => $user->id,
                'recipient_id' => $recipient->id,
                'body' => trim($validated['body']),
            ]);

            $recipient->notify(new NewDirectMessageNotification($message->load('sender:id,name')));
        });

        $this->reset(['body']);
        $this->refreshMessenger($user, $branch);
    }

    public function markAsRead(int $messageId): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $branch = $this->currentBranch($user);

        abort_unless($branch instanceof Branch, 403);

        $message = Message::query()
            ->where('branch_id', $branch->id)
            ->where('recipient_id', $user->id)
            ->where('sender_id', $this->activeContactId)
            ->whereKey($messageId)
            ->firstOrFail();

        if ($message->read_at === null) {
            DB::transaction(function () use ($message, $user): void {
                $message->forceFill(['read_at' => now()])->save();
                $user->unreadNotifications()
                    ->where('type', NewDirectMessageNotification::class)
                    ->whereJsonContains('data->message_id', $message->getKey())
                    ->update(['read_at' => now()]);
            });
        }

        $this->refreshMessenger($user, $branch);
    }

    /**
     * @return array<int, array{
     *     id: int,
     *     name: string,
     *     initial: string,
     *     last_message: string,
     *     last_message_at: string,
     *     sort_at: int,
     *     unread_count: int
     * }>
     */
    public function filteredContacts(): array
    {
        $search = Str::lower(trim($this->search));

        return array_values(array_filter(
            $this->contacts,
            fn (array $contact): bool => (! $this->showUnreadOnly || $contact['unread_count'] > 0)
                && ($search === '' || Str::contains(Str::lower($contact['name']), $search)),
        ));
    }

    private function currentBranch(User $user): ?Branch
    {
        if ($user->current_branch_id === null) {
            return null;
        }

        return $user->branches()
            ->whereKey($user->current_branch_id)
            ->where('branches.is_active', true)
            ->first();
    }

    private function refreshMessenger(User $user, Branch $branch): void
    {
        $this->branchName = $branch->name;
        $unreadCounts = Message::query()
            ->where('branch_id', $branch->id)
            ->where('recipient_id', $user->id)
            ->whereNull('read_at')
            ->selectRaw('sender_id, COUNT(*) AS unread_count')
            ->groupBy('sender_id')
            ->pluck('unread_count', 'sender_id')
            ->all();
        $recentMessagesByContact = [];

        Message::query()
            ->where('branch_id', $branch->id)
            ->where(function (Builder $query) use ($user): void {
                $query->where('sender_id', $user->id)
                    ->orWhere('recipient_id', $user->id);
            })
            ->latest('created_at')
            ->latest('id')
            ->limit(100)
            ->get(['id', 'sender_id', 'recipient_id', 'body', 'created_at'])
            ->each(function (Message $message) use (&$recentMessagesByContact, $user): void {
                $contactId = $message->sender_id === $user->id
                    ? $message->recipient_id
                    : $message->sender_id;

                if (array_key_exists($contactId, $recentMessagesByContact)) {
                    return;
                }

                $recentMessagesByContact[$contactId] = [
                    'body' => ($message->sender_id === $user->id ? 'You: ' : '').Str::limit($message->body, 60),
                    'created_at' => $message->created_at->diffForHumans(),
                    'sort_at' => $message->created_at->timestamp,
                ];
            });

        $this->contacts = $branch->users()
            ->where('users.id', '!=', $user->id)
            ->orderBy('users.name')
            ->get(['users.id', 'users.name'])
            ->map(fn (User $contact): array => [
                'id' => (int) $contact->id,
                'name' => $contact->name,
                'initial' => Str::upper(Str::substr($contact->name, 0, 1)),
                'last_message' => $recentMessagesByContact[$contact->id]['body'] ?? 'Start a conversation',
                'last_message_at' => $recentMessagesByContact[$contact->id]['created_at'] ?? '',
                'sort_at' => $recentMessagesByContact[$contact->id]['sort_at'] ?? 0,
                'unread_count' => (int) ($unreadCounts[$contact->id] ?? 0),
            ])
            ->sortByDesc('sort_at')
            ->values()
            ->all();

        if (! collect($this->contacts)->contains('id', $this->activeContactId)) {
            $this->activeContactId = $this->contacts[0]['id'] ?? 0;
        }

        if ($this->activeContactId > 0) {
            $this->loadConversation($user, $branch, $this->activeContactId);

            return;
        }

        $this->activeContactName = '';
        $this->activeContactInitial = '';
        $this->messages = [];
    }

    private function loadConversation(User $user, Branch $branch, int $contactId): void
    {
        $contact = $branch->users()
            ->whereKey($contactId)
            ->where('users.id', '!=', $user->id)
            ->firstOrFail();

        $this->activeContactName = $contact->name;
        $this->activeContactInitial = Str::upper(Str::substr($contact->name, 0, 1));
        $this->messages = Message::query()
            ->where('branch_id', $branch->id)
            ->where(function (Builder $query) use ($user, $contactId): void {
                $query->where(function (Builder $query) use ($user, $contactId): void {
                    $query->where('sender_id', $user->id)
                        ->where('recipient_id', $contactId);
                })->orWhere(function (Builder $query) use ($user, $contactId): void {
                    $query->where('sender_id', $contactId)
                        ->where('recipient_id', $user->id);
                });
            })
            ->latest('created_at')
            ->latest('id')
            ->limit(100)
            ->get(['id', 'sender_id', 'recipient_id', 'body', 'created_at', 'read_at'])
            ->reverse()
            ->values()
            ->map(fn (Message $message): array => [
                'id' => (int) $message->id,
                'body' => $message->body,
                'created_at' => $message->created_at->diffForHumans(),
                'is_outgoing' => $message->sender_id === $user->id,
                'is_unread' => $message->recipient_id === $user->id && $message->read_at === null,
            ])
            ->all();
    }
};
?>

<div>
    <div class="messenger-container mx-auto w-full max-w-[100rem]">
        @if ($branchName === '')
            <section class="phase1-card flex flex-col gap-2">
                <h2 class="text-lg font-semibold text-ink">Branch setup required</h2>
                <p class="text-sm text-muted">Create or join a branch before you can send and receive team messages.</p>
                <a class="text-sm font-semibold text-brand hover:underline" href="{{ route('setup') }}">Open workspace setup</a>
            </section>
        @else
                    <div class="messenger-shell grid w-full overflow-hidden rounded-2xl border border-border bg-surface shadow-sm" data-show-thread="{{ $showThread ? 'true' : 'false' }}" data-show-details="{{ $showDetails ? 'true' : 'false' }}">
                <aside class="messenger-contacts min-h-0 flex-col border-r border-border bg-surface" aria-label="Chats">
                    <div class="flex flex-col gap-4 border-b border-border p-4">
                        <div class="flex items-center justify-between gap-3">
                            <div class="min-w-0">
                                <h2 class="text-xl font-semibold tracking-tight text-ink">Chats</h2>
                                <p class="truncate text-xs text-muted">{{ $branchName }}</p>
                            </div>
                            <span class="grid size-9 shrink-0 place-items-center rounded-full bg-brand-soft text-brand" aria-hidden="true">
                                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M12 5v14M5 12h14"></path>
                                </svg>
                            </span>
                        </div>

                        <label class="relative block">
                            <span class="sr-only">Search chats</span>
                            <svg class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <circle cx="11" cy="11" r="7"></circle>
                                <path d="m20 20-4-4"></path>
                            </svg>
                            <input class="w-full rounded-full border border-border bg-app py-2 pl-9 pr-3 text-sm text-ink outline-none transition placeholder:text-muted focus:border-brand focus:ring-2 focus:ring-brand/20" type="search" wire:model.live.debounce.250ms="search" placeholder="Search chats">
                        </label>

                        <div class="flex items-center gap-1" role="group" aria-label="Filter chats">
                            <button @class([
                                'rounded-full px-3 py-1.5 text-xs font-semibold transition',
                                'bg-brand-soft text-brand' => ! $showUnreadOnly,
                                'text-muted hover:bg-app' => $showUnreadOnly,
                            ]) type="button" wire:click="$set('showUnreadOnly', false)">All</button>
                            <button @class([
                                'rounded-full px-3 py-1.5 text-xs font-semibold transition',
                                'bg-brand-soft text-brand' => $showUnreadOnly,
                                'text-muted hover:bg-app' => ! $showUnreadOnly,
                            ]) type="button" wire:click="$set('showUnreadOnly', true)">Unread</button>
                        </div>
                    </div>

                    <nav class="min-h-0 flex-1 overflow-y-auto p-2" aria-label="Conversations">
                        @forelse ($this->filteredContacts() as $contact)
                            <button
                                @class([
                                    'flex w-full min-w-0 items-center gap-3 rounded-xl px-3 py-3 text-left transition hover:bg-app focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand',
                                    'bg-brand-soft' => $activeContactId === $contact['id'],
                                ])
                                type="button"
                                wire:key="contact-{{ $contact['id'] }}"
                                wire:click="selectContact({{ $contact['id'] }})"
                                aria-current="{{ $activeContactId === $contact['id'] ? 'true' : 'false' }}"
                            >
                                <span class="grid size-10 shrink-0 place-items-center rounded-full bg-brand/10 text-sm font-semibold text-brand">{{ $contact['initial'] }}</span>
                                <span class="min-w-0 flex-1">
                                    <span class="flex items-center justify-between gap-2">
                                        <span class="truncate text-sm font-semibold text-ink">{{ $contact['name'] }}</span>
                                        @if ($contact['last_message_at'] !== '')
                                            <time class="shrink-0 text-[10px] text-muted">{{ $contact['last_message_at'] }}</time>
                                        @endif
                                    </span>
                                    <span class="mt-1 flex items-center justify-between gap-2">
                                        <span class="truncate text-xs text-muted">{{ $contact['last_message'] }}</span>
                                        @if ($contact['unread_count'] > 0)
                                            <span class="grid size-5 shrink-0 place-items-center rounded-full bg-brand text-[10px] font-bold text-brand-foreground">{{ $contact['unread_count'] > 9 ? '9+' : $contact['unread_count'] }}</span>
                                        @endif
                                    </span>
                                </span>
                            </button>
                        @empty
                            <p class="px-3 py-6 text-center text-sm text-muted">
                                {{ $contacts === [] ? 'No other team members in this branch yet.' : 'No chats match this filter.' }}
                            </p>
                        @endforelse
                    </nav>
                </aside>

                <main class="messenger-thread min-h-0 flex-col bg-surface" aria-label="Message conversation">
                    @if ($activeContactId > 0)
                        <header class="flex shrink-0 items-center gap-3 border-b border-border px-4 py-3 sm:px-5">
                            <button class="grid size-9 shrink-0 place-items-center rounded-full text-muted transition hover:bg-app hover:text-ink focus-visible:outline-2 focus-visible:outline-brand md:hidden" type="button" wire:click="backToContacts" aria-label="Back to chats">
                                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="m15 18-6-6 6-6"></path>
                                </svg>
                            </button>
                            <span class="grid size-10 shrink-0 place-items-center rounded-full bg-brand/10 text-sm font-semibold text-brand">{{ $activeContactInitial }}</span>
                            <div class="min-w-0">
                                <h2 class="truncate text-sm font-semibold text-ink">{{ $activeContactName }}</h2>
                                <p class="truncate text-xs text-muted">Member of {{ $branchName }}</p>
                            </div>
                            <button
                                class="messenger-details-toggle size-9 shrink-0 place-items-center rounded-full text-muted transition hover:bg-app hover:text-ink focus-visible:outline-2 focus-visible:outline-brand"
                                type="button"
                                wire:click="toggleDetails"
                                aria-label="{{ $showDetails ? 'Hide' : 'Show' }} chat details"
                                aria-expanded="{{ $showDetails ? 'true' : 'false' }}"
                                title="{{ $showDetails ? 'Hide' : 'Show' }} chat details"
                            >
                                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="12" r="9"></circle>
                                    <path d="M12 11v5M12 8h.01"></path>
                                </svg>
                            </button>
                        </header>

                        <section class="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto p-4 sm:p-6" role="log" aria-label="Conversation with {{ $activeContactName }}" aria-live="polite">
                            @forelse ($messages as $message)
                                <article @class([
                                    'flex w-full',
                                    'justify-end' => $message['is_outgoing'],
                                    'justify-start' => ! $message['is_outgoing'],
                                ]) wire:key="conversation-message-{{ $message['id'] }}">
                                    <div class="flex max-w-[88%] flex-col gap-1 sm:max-w-[75%]">
                                        <p @class([
                                            'whitespace-pre-wrap break-words rounded-2xl px-4 py-2.5 text-sm leading-6',
                                            'rounded-br-md bg-brand text-brand-foreground' => $message['is_outgoing'],
                                            'rounded-bl-md bg-app text-ink' => ! $message['is_outgoing'],
                                        ])>{{ $message['body'] }}</p>
                                        <div @class([
                                            'flex items-center gap-2 text-[11px] text-muted',
                                            'justify-end' => $message['is_outgoing'],
                                        ])>
                                            <time>{{ $message['created_at'] }}</time>
                                            @if ($message['is_unread'])
                                                <button class="font-medium text-brand hover:underline" type="button" wire:click="markAsRead({{ $message['id'] }})" wire:loading.attr="disabled" wire:target="markAsRead({{ $message['id'] }})">Mark read</button>
                                            @endif
                                        </div>
                                    </div>
                                </article>
                            @empty
                                <div class="m-auto flex max-w-sm flex-col items-center gap-3 text-center">
                                    <span class="grid size-14 place-items-center rounded-full bg-brand-soft text-brand">
                                        <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.4 8.4 0 0 1 3.8-.9h.5a8.5 8.5 0 0 1 8 8v.5Z"></path>
                                        </svg>
                                    </span>
                                    <div>
                                        <p class="font-semibold text-ink">Start a conversation</p>
                                        <p class="mt-1 text-sm text-muted">Send a message to {{ $activeContactName }}.</p>
                                    </div>
                                </div>
                            @endforelse
                        </section>

                        <form class="flex shrink-0 items-end gap-3 border-t border-border p-3 sm:p-4" wire:submit="sendMessage">
                            <div class="min-w-0 flex-1">
                                <label class="sr-only" for="message-body">Write a message</label>
                                <textarea id="message-body" class="max-h-36 min-h-11 w-full resize-y rounded-2xl border border-border bg-app px-4 py-3 text-sm text-ink outline-none transition placeholder:text-muted focus:border-brand focus:ring-2 focus:ring-brand/20" wire:model="body" maxlength="5000" rows="1" placeholder="Message {{ $activeContactName }}" required></textarea>
                                @error('body') <p class="phase1-error px-2 pt-1">{{ $message }}</p> @enderror
                                @error('activeContactId') <p class="phase1-error px-2 pt-1">{{ $message }}</p> @enderror
                            </div>
                            <button class="grid size-11 shrink-0 place-items-center rounded-full bg-brand text-brand-foreground transition hover:bg-brand-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand disabled:cursor-not-allowed disabled:opacity-60" type="submit" wire:loading.attr="disabled" wire:target="sendMessage" aria-label="Send message">
                                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="m22 2-7 20-4-9-9-4Z"></path>
                                    <path d="M22 2 11 13"></path>
                                </svg>
                            </button>
                        </form>
                    @else
                        <div class="m-auto flex max-w-sm flex-col items-center gap-3 p-8 text-center">
                            <span class="grid size-14 place-items-center rounded-full bg-brand-soft text-brand">
                                <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.4 8.4 0 0 1 3.8-.9h.5a8.5 8.5 0 0 1 8 8v.5Z"></path>
                                </svg>
                            </span>
                            <div>
                                <h2 class="font-semibold text-ink">Your branch chats</h2>
                                <p class="mt-1 text-sm text-muted">Choose a team member to start a conversation.</p>
                            </div>
                        </div>
                    @endif
                </main>

                <aside class="messenger-details min-h-0 flex-col items-center gap-5 overflow-y-auto border-l border-border bg-surface px-5 py-6 text-center" aria-label="Chat details">
                    @if ($activeContactId > 0)
                        <div class="flex w-full items-center justify-between gap-3">
                            <h2 class="text-sm font-semibold text-ink">Chat info</h2>
                            <button class="grid size-8 place-items-center rounded-full text-muted transition hover:bg-app hover:text-ink focus-visible:outline-2 focus-visible:outline-brand" type="button" wire:click="toggleDetails" aria-label="Close chat details">
                                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="m18 6-12 12M6 6l12 12"></path>
                                </svg>
                            </button>
                        </div>
                        <span class="grid size-16 place-items-center rounded-full bg-brand/10 text-xl font-semibold text-brand">{{ $activeContactInitial }}</span>
                        <div class="flex flex-col gap-1">
                            <h2 class="text-base font-semibold text-ink">{{ $activeContactName }}</h2>
                            <p class="text-xs text-muted">Branch team member</p>
                        </div>
                    @else
                        <span class="grid size-16 place-items-center rounded-full bg-brand-soft text-brand">
                            <svg class="size-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                                <circle cx="10" cy="7" r="4"></circle>
                                <path d="M20 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"></path>
                            </svg>
                        </span>
                        <p class="text-sm font-semibold text-ink">Choose a chat to view its details.</p>
                    @endif

                    <div class="w-full border-t border-border pt-4 text-left">
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-muted">Branch</h3>
                        <p class="mt-2 text-sm font-medium text-ink">{{ $branchName }}</p>
                        <p class="mt-1 text-xs leading-5 text-muted">Messages and recipients are limited to this branch.</p>
                    </div>
                </aside>
            </div>
        @endif
    </div>
</div>
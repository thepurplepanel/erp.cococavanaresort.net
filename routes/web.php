<?php

use App\Http\Middleware\SetCurrentBranch;
use App\Models\Message;
use App\Models\User;
use App\Notifications\NewDirectMessageNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::redirect('/', 'dashboard');

Route::middleware(['auth', SetCurrentBranch::class])->group(function () {
    Route::livewire('/dashboard', 'pages::dashboard')->name('dashboard');
    Route::livewire('/setup', 'pages::setup')->name('setup');
    Route::livewire('/account', 'pages::account')->name('account');
    Route::livewire('/messages', 'pages::messages')->name('messages');
    Route::livewire('/branches', 'pages::branches')->middleware('can:branches.view')->name('branches');
    Route::livewire('/team', 'pages::team')->middleware('can:users.view')->name('team');
    Route::livewire('/roles', 'pages::roles')->middleware('can:roles.view')->name('roles');
    Route::livewire('/settings', 'pages::settings')->middleware('can:settings.view')->name('settings');
    Route::livewire('/activity', 'pages::activity')->middleware('can:activity-log.view')->name('activity');

    Route::post('/branches/switch', function (Request $request): RedirectResponse {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        $validated = $request->validate([
            'branch_id' => ['required', 'integer'],
        ]);
        $branch = $user->branches()
            ->whereKey($validated['branch_id'])
            ->where('branches.is_active', true)
            ->firstOrFail();

        $user->switchToBranch($branch);

        return redirect()->route('dashboard');
    })->name('branches.switch');

    Route::post('/notifications/{notification}/open', function (Request $request, string $notification): RedirectResponse {
        $user = $request->user();

        abort_unless($user instanceof User, 403);
        abort_if($user->current_branch_id === null, 404);

        $databaseNotification = $user->notifications()
            ->whereKey($notification)
            ->where('type', NewDirectMessageNotification::class)
            ->firstOrFail();
        $notificationData = $databaseNotification->data;

        abort_unless((int) ($notificationData['branch_id'] ?? 0) === (int) $user->current_branch_id, 404);

        $messageId = $notificationData['message_id'] ?? null;
        abort_unless(is_numeric($messageId), 404);

        $message = Message::query()
            ->where('branch_id', $user->current_branch_id)
            ->where('recipient_id', $user->id)
            ->whereKey($messageId)
            ->firstOrFail();

        DB::transaction(function () use ($databaseNotification, $message): void {
            $message->forceFill(['read_at' => $message->read_at ?? now()])->save();
            $databaseNotification->markAsRead();
        });

        return redirect()->route('messages');
    })->name('notifications.open');

    Route::post('/logout', function () {
        auth()->logout();
        session()->invalidate();
        session()->regenerateToken();

        return redirect()->route('login');
    })->name('logout');

    Route::get('/logout', function () {
        auth()->logout();
        session()->invalidate();
        session()->regenerateToken();

        return redirect()->route('login');
    })->name('logout.get');
});

Route::middleware('guest')->group(function () {
    Route::livewire('/login', 'pages::auth.login')->name('login');
});

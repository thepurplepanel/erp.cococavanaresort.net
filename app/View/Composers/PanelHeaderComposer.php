<?php

namespace App\View\Composers;

use App\Models\Message;
use App\Models\User;
use App\Notifications\NewDirectMessageNotification;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PanelHeaderComposer
{
    public function compose(View $view): void
    {
        $user = auth()->user();
        $currentBranchId = $user instanceof User && $user->current_branch_id !== null
            ? $user->branches()
                ->whereKey($user->current_branch_id)
                ->where('branches.is_active', true)
                ->value('branches.id')
            : null;
        $recentMessages = collect();
        $unreadMessageCount = 0;
        $recentNotifications = collect();
        $unreadNotificationCount = 0;

        if ($user instanceof User && $currentBranchId !== null) {
            $messageQuery = Message::query()
                ->where('branch_id', $currentBranchId)
                ->where('recipient_id', $user->id);

            $unreadMessageCount = (clone $messageQuery)->whereNull('read_at')->count();
            $recentMessages = $messageQuery
                ->with('sender:id,name')
                ->latest('created_at')
                ->limit(5)
                ->get(['id', 'sender_id', 'body', 'created_at'])
                ->map(fn (Message $message): array => [
                    'sender_name' => $message->sender->name,
                    'body_preview' => Str::limit($message->body, 90),
                    'created_at' => $message->created_at->diffForHumans(),
                ]);

            $notificationQuery = $user->unreadNotifications()
                ->where('type', NewDirectMessageNotification::class)
                ->where('data->branch_id', $currentBranchId);

            $unreadNotificationCount = (clone $notificationQuery)->count();
            $recentNotifications = $notificationQuery
                ->latest()
                ->limit(5)
                ->get(['id', 'data', 'created_at'])
                ->map(fn (DatabaseNotification $notification): array => [
                    'id' => (string) $notification->getKey(),
                    'sender_name' => $notification->data['sender_name'] ?? 'Team member',
                    'body_preview' => $notification->data['body_preview'] ?? 'You have a new message.',
                    'created_at' => $notification->created_at->diffForHumans(),
                ]);
        }

        $view->with([
            'recentMessages' => $recentMessages,
            'unreadMessageCount' => $unreadMessageCount,
            'recentNotifications' => $recentNotifications,
            'unreadNotificationCount' => $unreadNotificationCount,
        ]);
    }
}

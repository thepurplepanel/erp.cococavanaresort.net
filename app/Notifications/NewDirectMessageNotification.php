<?php

namespace App\Notifications;

use App\Models\Message;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class NewDirectMessageNotification extends Notification
{
    use Queueable;

    public function __construct(public Message $message) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'message_id' => $this->message->getKey(),
            'branch_id' => $this->message->branch_id,
            'sender_name' => $this->message->sender->name,
            'body_preview' => Str::limit($this->message->body, 120),
        ];
    }
}

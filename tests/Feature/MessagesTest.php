<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Message;
use App\Models\User;
use App\Notifications\NewDirectMessageNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MessagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_unassigned_user_can_open_messages_page_and_get_branch_setup_guidance(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('messages'))
            ->assertOk()
            ->assertSeeText('Branch setup required')
            ->assertSee(route('setup'));
    }

    public function test_branch_member_can_send_a_direct_message_and_database_notification(): void
    {
        $branch = Branch::factory()->create();
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $this->assignToBranch($sender, $branch);
        $this->assignToBranch($recipient, $branch);

        Livewire::actingAs($sender)
            ->test('pages::messages')
            ->set('activeContactId', $recipient->id)
            ->set('body', 'The guest has arrived.')
            ->call('sendMessage')
            ->assertHasNoErrors()
            ->assertSee('The guest has arrived.');

        $message = Message::query()->firstOrFail();
        $this->assertSame($branch->id, $message->branch_id);
        $this->assertSame($sender->id, $message->sender_id);
        $this->assertSame($recipient->id, $message->recipient_id);
        $this->assertSame('The guest has arrived.', $message->body);

        $notification = $recipient->notifications()->firstOrFail();
        $this->assertSame(NewDirectMessageNotification::class, $notification->type);
        $this->assertSame($branch->id, $notification->data['branch_id']);
        $this->assertSame($message->id, $notification->data['message_id']);
        $this->assertSame($sender->name, $notification->data['sender_name']);

        Livewire::actingAs($recipient)
            ->test('pages::messages')
            ->call('markAsRead', $message->id)
            ->assertHasNoErrors();

        $this->assertNotNull($message->fresh()->read_at);
        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_message_recipient_must_be_a_different_member_of_the_active_branch(): void
    {
        $branch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $sender = User::factory()->create();
        $outsider = User::factory()->create();
        $member = User::factory()->create();
        $this->assignToBranch($sender, $branch);
        $this->assignToBranch($outsider, $otherBranch);
        $this->assignToBranch($member, $branch);

        Livewire::actingAs($sender)
            ->test('pages::messages')
            ->set('activeContactId', $outsider->id)
            ->set('body', 'This should not be sent.')
            ->call('sendMessage')
            ->assertHasErrors(['activeContactId']);

        Livewire::actingAs($sender)
            ->test('pages::messages')
            ->set('activeContactId', $sender->id)
            ->set('body', 'A message to myself.')
            ->call('sendMessage')
            ->assertHasErrors(['activeContactId']);

        Livewire::actingAs($sender)
            ->test('pages::messages')
            ->set('activeContactId', $member->id)
            ->set('body', '   ')
            ->call('sendMessage')
            ->assertHasErrors(['body']);

        $this->assertDatabaseCount('messages', 0);
        $this->assertCount(0, $outsider->notifications);
    }

    public function test_messenger_contacts_and_conversation_are_scoped_to_the_active_branch(): void
    {
        $currentBranch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $recipient = User::factory()->create();
        $currentContact = User::factory()->create(['name' => 'Current branch teammate']);
        $otherContact = User::factory()->create(['name' => 'Other branch teammate']);
        $this->assignToBranch($recipient, $currentBranch);
        $recipient->branches()->attach($otherBranch);
        $this->assignToBranch($currentContact, $currentBranch);
        $this->assignToBranch($otherContact, $otherBranch);

        $currentBranch->messages()->create([
            'sender_id' => $currentContact->id,
            'recipient_id' => $recipient->id,
            'body' => 'Visible branch conversation.',
        ]);
        $otherBranch->messages()->create([
            'sender_id' => $otherContact->id,
            'recipient_id' => $recipient->id,
            'body' => 'Hidden branch conversation.',
        ]);

        Livewire::actingAs($recipient)
            ->test('pages::messages')
            ->assertSee('messenger-container', false)
            ->assertSee('messenger-shell grid w-full overflow-hidden', false)
            ->assertDontSee('messenger-shell grid w-full grid-cols-1', false)
            ->assertSee('Current branch teammate')
            ->assertSee('Visible branch conversation.')
            ->assertDontSee('Other branch teammate')
            ->assertDontSee('Hidden branch conversation.')
            ->call('selectContact', $currentContact->id)
            ->assertSet('activeContactId', $currentContact->id)
            ->assertSet('showThread', true)
            ->call('toggleDetails')
            ->assertSet('showDetails', true);
    }

    public function test_notification_open_is_user_and_branch_scoped_and_marks_message_read(): void
    {
        $currentBranch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $recipient = User::factory()->create();
        $sender = User::factory()->create();
        $attacker = User::factory()->create();
        $this->assignToBranch($recipient, $currentBranch);
        $recipient->branches()->attach($otherBranch);
        $this->assignToBranch($sender, $currentBranch);
        $this->assignToBranch($attacker, $currentBranch);

        $currentMessage = $currentBranch->messages()->create([
            'sender_id' => $sender->id,
            'recipient_id' => $recipient->id,
            'body' => 'Current branch message.',
        ]);
        $recipient->notify(new NewDirectMessageNotification($currentMessage->load('sender')));
        $currentNotification = $recipient->notifications()
            ->where('data->message_id', $currentMessage->id)
            ->firstOrFail();

        $otherSender = User::factory()->create();
        $this->assignToBranch($otherSender, $otherBranch);
        $otherMessage = $otherBranch->messages()->create([
            'sender_id' => $otherSender->id,
            'recipient_id' => $recipient->id,
            'body' => 'Other branch message.',
        ]);
        $recipient->notify(new NewDirectMessageNotification($otherMessage->load('sender')));
        $otherNotification = $recipient->notifications()
            ->where('data->message_id', $otherMessage->id)
            ->firstOrFail();

        $this->actingAs($attacker)
            ->post(route('notifications.open', $currentNotification->id))
            ->assertNotFound();

        $this->actingAs($recipient)
            ->post(route('notifications.open', $otherNotification->id))
            ->assertNotFound();

        $this->assertNull($currentMessage->fresh()->read_at);
        $this->assertNull($otherMessage->fresh()->read_at);

        $this->post(route('notifications.open', $currentNotification->id))
            ->assertRedirect(route('messages'));

        $this->assertNotNull($currentMessage->fresh()->read_at);
        $this->assertNotNull($currentNotification->fresh()->read_at);
        $this->assertNull($otherNotification->fresh()->read_at);
    }

    public function test_header_dropdowns_show_only_unread_items_from_the_active_branch(): void
    {
        $currentBranch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $recipient = User::factory()->create();
        $currentSender = User::factory()->create();
        $otherSender = User::factory()->create();
        $this->assignToBranch($recipient, $currentBranch);
        $recipient->branches()->attach($otherBranch);
        $this->assignToBranch($currentSender, $currentBranch);
        $this->assignToBranch($otherSender, $otherBranch);

        $currentMessage = $currentBranch->messages()->create([
            'sender_id' => $currentSender->id,
            'recipient_id' => $recipient->id,
            'body' => 'Visible current branch message.',
        ]);
        $recipient->notify(new NewDirectMessageNotification($currentMessage->load('sender')));

        $otherMessage = $otherBranch->messages()->create([
            'sender_id' => $otherSender->id,
            'recipient_id' => $recipient->id,
            'body' => 'Hidden other branch message.',
        ]);
        $recipient->notify(new NewDirectMessageNotification($otherMessage->load('sender')));

        $this->actingAs($recipient)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('aria-label="Messages, 1 unread"', false)
            ->assertSee('aria-label="Notifications, 1 unread"', false)
            ->assertSee('Visible current branch message.')
            ->assertDontSee('Hidden other branch message.');
    }

    private function assignToBranch(User $user, Branch $branch): void
    {
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);
    }
}

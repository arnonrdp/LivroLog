<?php

namespace App\Events;

use App\Models\Notification;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

// Now, not queued: the queue only drains once a minute (bootstrap/app.php)
class NewNotification implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * The notification instance.
     */
    public Notification $notification;

    /**
     * Create a new event instance.
     */
    public function __construct(Notification $notification)
    {
        $this->notification = $notification->load('actor:id,display_name,username,avatar');
    }

    /**
     * Push to the recipient's open tabs. A Reverb outage must not fail the like/follow that caused it,
     * and the bell still loads it from the API.
     */
    public static function send(Notification $notification): void
    {
        // A statement, not a returned value: PendingBroadcast dispatches when destroyed, which must happen inside rescue()
        rescue(function () use ($notification) {
            broadcast(new static($notification))->toOthers();
        });
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('notifications.'.$this->notification->user_id),
        ];
    }

    /**
     * Get the data to broadcast.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'id' => $this->notification->id,
            'type' => $this->notification->type,
            'actor' => [
                'id' => $this->notification->actor->id,
                'display_name' => $this->notification->actor->display_name,
                'username' => $this->notification->actor->username,
                'avatar' => $this->notification->actor->avatar,
            ],
            'data' => $this->notification->data,
            'read_at' => null,
            'is_read' => false,
            'created_at' => $this->notification->created_at->toISOString(),
        ];
    }

    /**
     * The event's broadcast name.
     */
    public function broadcastAs(): string
    {
        return 'notification.new';
    }
}

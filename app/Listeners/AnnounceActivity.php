<?php

namespace App\Listeners;

use App\Events\UserActivity;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Push\WebPush;
use Illuminate\Notifications\Events\NotificationSent;

/** Once a notification is saved, tells the person's open pages and the devices they asked us to alert. */
class AnnounceActivity
{
    public function __construct(private WebPush $push) {}

    public function handle(NotificationSent $event): void
    {
        if ($event->channel !== 'database' || ! $event->notifiable instanceof User) {
            return;
        }

        UserActivity::dispatch($event->notifiable);

        // One broken device must not stop the others, and a retry would alert those twice.
        PushSubscription::where('user_id', $event->notifiable->id)->get()->each(fn (PushSubscription $device) => rescue(fn () => $this->push->send($device)));
    }
}

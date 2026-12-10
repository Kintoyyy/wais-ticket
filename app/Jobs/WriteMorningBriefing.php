<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\MorningBriefingNotice;
use App\Services\Ai\Briefing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Writes one person's morning briefing and sends it. */
class WriteMorningBriefing implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public User $user) {}

    public function handle(Briefing $briefing): void
    {
        $user = $this->user->fresh();

        // They may have turned it off, or left, since this was queued.
        if (! $user?->morning_briefing || ! $user->is_active || ! $user->isStaff()) {
            return;
        }

        $user->notify(new MorningBriefingNotice($briefing->for($user, fresh: true)));
    }
}

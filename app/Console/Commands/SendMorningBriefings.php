<?php

namespace App\Console\Commands;

use App\Jobs\WriteMorningBriefing;
use App\Models\User;
use App\Services\Ai\Briefing;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('briefing:send')]
#[Description('On working days, send the morning briefing to each of our team who turned it on')]
class SendMorningBriefings extends Command
{
    public function handle(): int
    {
        if (! Briefing::isWorkingDay(Briefing::today())) {
            return self::SUCCESS;
        }

        User::whereNull('telco_id')->where('is_active', true)->where('morning_briefing', true)->get()
            ->each(fn (User $user) => WriteMorningBriefing::dispatch($user));

        return self::SUCCESS;
    }
}

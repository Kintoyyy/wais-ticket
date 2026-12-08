<?php

namespace App\Console\Commands;

use App\Jobs\WriteAiNote;
use App\Models\AiNote;
use App\Models\Asset;
use App\Models\Telco;
use App\Services\Ai\Assistant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('devices:check')]
#[Description('Have the AI look over every company\'s devices, if it is turned on')]
class CheckDevices extends Command
{
    public function handle(Assistant $assistant): int
    {
        if (! Assistant::enabled()) {
            return self::SUCCESS;
        }

        Telco::where('is_active', true)->get()
            ->filter(fn (Telco $telco) => $assistant->checkable($telco)->get()->contains(fn (Asset $asset) => $asset->isInScope()) && ! AiNote::latestFor($telco)?->isPending())
            ->each(fn (Telco $telco) => WriteAiNote::dispatch(AiNote::create(['subject_type' => $telco->getMorphClass(), 'subject_id' => $telco->id, 'state' => AiNote::PENDING]), announce: true));

        AiNote::where('created_at', '<', now()->subDays(90))->delete();

        return self::SUCCESS;
    }
}

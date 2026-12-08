<?php

namespace App\Jobs;

use App\Filament\Admin\Resources\TelcoResource;
use App\Models\AiNote;
use App\Models\Asset;
use App\Models\Telco;
use App\Notifications\StaffAlert;
use App\Services\Ai\AiException;
use App\Services\Ai\Assistant;
use App\Services\Support\OnCall;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;
use Throwable;

class WriteAiNote implements ShouldQueue
{
    use Queueable;

    /** Each try costs money, so people decide whether to try again. */
    public int $tries = 1;

    public int $timeout = 85;

    public bool $deleteWhenMissingModels = true;

    /** @param  bool  $announce  Tell supervisors about devices that were fine last time. */
    public function __construct(public AiNote $note, public bool $announce = false) {}

    public function handle(Assistant $assistant, OnCall $onCall): void
    {
        $subject = $this->note->subject;

        if (! $subject || $this->note->state !== AiNote::PENDING) {
            return;
        }

        $before = AiNote::lastAnswerFor($subject);

        try {
            $this->note->update(['result' => $assistant->look($subject), 'state' => AiNote::READY]);
        } catch (AiException $e) {
            $this->note->update(['state' => AiNote::FAILED, 'error' => $e->getMessage()]);

            return;
        }

        if ($this->announce && $subject instanceof Telco) {
            $this->announceProblems($subject, $before, $onCall);
        }
    }

    public function failed(?Throwable $e): void
    {
        $this->note->update(['state' => AiNote::FAILED, 'error' => 'Something went wrong. Try again.']);
    }

    private function announceProblems(Telco $telco, ?AiNote $before, OnCall $onCall): void
    {
        $known = collect($before?->result['devices'] ?? [])->where('status', 'problem')->pluck('id');
        $new = collect($this->note->result['devices'])->where('status', 'problem')->whereNotIn('id', $known);
        $names = Asset::findMany($new->pluck('id'))->pluck('name', 'id');

        if ($new->isNotEmpty()) {
            Notification::send($onCall->supervisors(), new StaffAlert(
                "Devices to check: {$telco->name}",
                $new->take(5)->map(fn (array $device) => "{$names[$device['id']]}: {$device['reason']}")->implode("\n"),
                TelcoResource::getUrl('view', ['record' => $telco], panel: 'admin'),
            ));
        }
    }
}

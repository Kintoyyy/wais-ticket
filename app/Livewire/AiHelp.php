<?php

namespace App\Livewire;

use App\Jobs\WriteAiNote;
use App\Models\AiNote;
use App\Models\Asset;
use App\Models\Telco;
use App\Models\Ticket;
use App\Services\Ai\Assistant;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** "Summarize" on a ticket and "Check" on a device or company. Staff only. */
class AiHelp extends Component
{
    /** @var class-string<Ticket|Asset|Telco> */
    #[Locked]
    public string $type;

    #[Locked]
    public int $recordId;

    public function mount(Model $record): void
    {
        $this->type = $record::class;
        $this->recordId = $record->getKey();
    }

    public function start(): void
    {
        abort_unless(auth()->user()?->isStaff() && Assistant::enabled(), 403);
        $subject = $this->subject();

        if (AiNote::latestFor($subject)?->isPending()) {
            return;
        }

        WriteAiNote::dispatch(AiNote::create([
            'subject_type' => $subject->getMorphClass(), 'subject_id' => $subject->getKey(), 'state' => AiNote::PENDING, 'requested_by_id' => auth()->id(),
        ]));
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->isStaff(), 403);
        $subject = $this->subject();
        $latest = AiNote::latestFor($subject);
        $answer = $latest?->state === AiNote::READY ? $latest : AiNote::lastAnswerFor($subject);

        return view('livewire.ai-help', [
            'subject' => $subject,
            'isPending' => $latest?->isPending() ?? false,
            'error' => match (true) {
                $latest?->state === AiNote::FAILED => $latest->error,
                $latest?->state === AiNote::PENDING && ! $latest->isPending() => 'Something went wrong. Try again.',
                default => null,
            },
            'answer' => $answer,
            'isOutdated' => $answer && $subject instanceof Ticket && $subject->last_activity_at?->gt($answer->created_at),
            'devices' => $answer && $subject instanceof Telco ? Asset::findMany(collect($answer->result['devices'])->pluck('id'))->keyBy('id') : collect(),
        ]);
    }

    private function subject(): Ticket|Asset|Telco
    {
        return $this->type::findOrFail($this->recordId);
    }
}

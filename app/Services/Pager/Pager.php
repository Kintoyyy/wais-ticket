<?php

namespace App\Services\Pager;

use App\Enums\Severity;
use App\Enums\TicketStatus;
use App\Models\PagerCall;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\PageAlert;
use App\Services\Support\OnCall;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Reaches whoever is on call about an urgent ticket, one way after another in the order set in Settings, until someone acknowledges it. */
class Pager
{
    /** Nobody is coming by then, and the usual late alerts have gone out too. */
    private const GIVE_UP_HOURS = 4;

    /** The ways the pager can reach someone, as people see them. */
    public const CHANNELS = ['web' => 'web notification', 'ntfy' => 'phone app (ntfy)', 'telegram' => 'Telegram message', 'sms' => 'text message', 'email' => 'email'];

    /** The ways that make a sound on a phone. */
    private const WAKING = ['ntfy', 'telegram', 'sms'];

    /** Every minute at first, then every 5: ntfy's free service allows 250 messages a day. */
    private const QUICK_RINGS = 5;

    public function __construct(private Ntfy $ntfy, private OnCall $onCall) {}

    public static function enabled(): bool
    {
        return (bool) config('support.pager.enabled');
    }

    public static function isWaiting(Ticket $ticket): bool
    {
        return self::enabled()
            && ($ticket->severity === Severity::S1 || ($ticket->severity === Severity::S2 && config('support.pager.partial')))
            && $ticket->urgent_since?->gt(now()->subHours(self::GIVE_UP_HOURS))
            && ! $ticket->acknowledged_at
            && ! $ticket->merged_into_id
            && $ticket->status->isActive() && $ticket->status !== TicketStatus::WaitingTelco
            && $ticket->telco?->is_active;
    }

    /** Run every minute, and straight away for a ticket that has just changed. */
    public function checkAll(): void
    {
        if (! self::enabled()) {
            return;
        }

        Ticket::query()
            ->where(fn (Builder $q) => $q->active()->whereNull('acknowledged_at')->where('urgent_since', '>', now()->subHours(self::GIVE_UP_HOURS)))
            ->orWhereHas('pagerCalls', fn (Builder $q) => $q->current())
            ->eachById(function (Ticket $ticket): void {
                // One ticket's problem must not stop the rest from ringing.
                rescue(fn () => $this->check($ticket));
            });
    }

    /** @return bool false when something else is already checking this ticket */
    public function check(Ticket $ticket): bool
    {
        if (! self::enabled()) {
            return true;
        }

        return Cache::lock("pager:{$ticket->id}", 120)->get(function () use ($ticket): bool {
            $ticket->refresh();

            self::isWaiting($ticket) ? $this->ring($ticket) : $this->stop($ticket);

            return true;
        });
    }

    private function ring(Ticket $ticket): void
    {
        $onCall = $this->onCall->people();
        $reached = $this->ringAll($ticket, $onCall);

        if (! $reached || $ticket->urgent_since->lte(now()->subMinutes((int) config('support.pager.escalate_minutes')))) {
            $this->ringAll($ticket, $this->onCall->supervisors());
        }
    }

    /**
     * @param  Collection<int, User>  $people
     * @return bool whether anyone can be woken up: a phone app, Telegram or a text that is working
     */
    private function ringAll(Ticket $ticket, Collection $people): bool
    {
        $current = $ticket->pagerCalls()->current()->get()->toBase()->keyBy('user_id');
        $steps = self::steps();
        $woken = false;

        foreach ($people as $person) {
            $ways = collect($steps)->pluck('channel')->filter(fn (string $channel) => self::canReach($person, $channel));

            if ($ways->isEmpty()) {
                continue;
            }

            $call = $current[$person->id] ?? $ticket->pagerCalls()->create(['user_id' => $person->id]);
            $this->advance($ticket, $person, $call, $steps);

            $woken = $woken || ($ways->intersect(self::WAKING)->isNotEmpty() && ! $call->error);
        }

        return $woken;
    }

    /**
     * The ways to reach someone, in order, and how many minutes each waits after the one before.
     *
     * @return list<array{channel: string, wait: int}>
     */
    public static function steps(): array
    {
        return collect(config('support.pager.steps'))->values()
            ->filter(fn (mixed $step) => is_array($step) && array_key_exists($step['channel'] ?? null, self::CHANNELS))
            ->unique('channel')
            ->map(fn (array $step) => ['channel' => $step['channel'], 'wait' => max(0, (int) ($step['wait'] ?? 0))])
            ->values()->all();
    }

    /** Whether this way can reach this person at all: it is set up, and so are they. */
    public static function canReach(User $person, string $channel): bool
    {
        return match ($channel) {
            'web' => true,
            'ntfy' => filled($person->ntfy_topic),
            'telegram' => filled(config('services.telegram.bot_token')) && filled($person->telegram_chat_id),
            'sms' => Semaphore::enabled() && Semaphore::number($person->phone) !== null,
            'email' => $person->email_verified_at !== null,
            default => false,
        };
    }

    /** Starts every step that is due. One that can't reach them is passed over, and the next one's wait counts from when it was due. */
    private function advance(Ticket $ticket, User $person, PagerCall $call, array $steps): void
    {
        while ($call->steps_done < count($steps)) {
            $step = $steps[$call->steps_done];
            $due = ($call->step_at ?? $call->created_at)->copy()->addMinutes($step['wait']);

            if ($due->isFuture()) {
                break;
            }

            if ($step['channel'] !== 'ntfy' && self::canReach($person, $step['channel']) && ! $this->notify($ticket, $person, $call, $step['channel'])) {
                // Already told about another ticket a moment ago. It goes out next minute.
                break;
            }

            $call->update(['steps_done' => $call->steps_done + 1, 'step_at' => $due]);
        }

        $ntfy = array_search('ntfy', array_column($steps, 'channel'), true);

        if ($ntfy !== false && $ntfy < $call->steps_done && filled($person->ntfy_topic) && ! $call->next_at?->isFuture()) {
            $this->ringOne($ticket, $person, $call);
        }
    }

    /** @return bool false when it should wait a minute, so many urgent tickets at once don't each send a text */
    private function notify(Ticket $ticket, User $person, PagerCall $call, string $channel): bool
    {
        if ($channel !== 'web' && ! Cache::add("pager:{$channel}:{$person->id}", true, 50)) {
            return false;
        }

        try {
            Notification::sendNow($person, new PageAlert($ticket, $channel));
            $call->update(['error' => null]);

            if ($channel !== 'web') {
                $ticket->events()->create(['type' => 'paged', 'data' => ['who' => $person->name, 'how' => $channel]]);
            }
        } catch (Throwable $e) {
            // The next step is there for when this one fails.
            $call->update(['error' => Str::limit($e instanceof PagerException || $e instanceof RuntimeException ? $e->getMessage() : 'Could not send the '.self::CHANNELS[$channel].'.', 250)]);
            report($e);
        }

        return true;
    }

    private function ringOne(Ticket $ticket, User $person, PagerCall $call): void
    {
        // Already ringing about something else.
        if (! Cache::add("pager:phone:{$person->id}", true, 45)) {
            return;
        }

        try {
            $this->ntfy->ring($person->ntfy_topic, "{$ticket->number}: {$ticket->severity->getLabel()}", "{$ticket->telco->name}\n{$ticket->subject}", $this->buttons($ticket, $call));
        } catch (PagerException $e) {
            $call->update(['error' => $e->getMessage(), 'next_at' => $e->refused ? now()->addMinutes(5) : now()->addSeconds(50)]);

            return;
        }

        $call->update(['error' => null, 'rings' => $call->rings + 1, 'next_at' => now()->addSeconds($call->rings < self::QUICK_RINGS ? 50 : 290)]);

        if ($call->rings === 1) {
            $ticket->events()->create(['type' => 'rang', 'data' => ['who' => $person->name]]);
        }
    }

    /** @return list<array<string, mixed>> */
    private function buttons(Ticket $ticket, PagerCall $call): array
    {
        // Their phone can't reach the app while it only runs on our own computer.
        if (in_array(parse_url(config('app.url'), PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
            return [];
        }

        return [
            ['action' => 'http', 'label' => 'I\'m on it', 'method' => 'POST', 'url' => url(URL::temporarySignedRoute('pager.answer', now()->addHours(self::GIVE_UP_HOURS), $call, absolute: false))],
            ['action' => 'view', 'label' => 'Open ticket', 'url' => url("/admin/tickets/{$ticket->id}")],
        ];
    }

    private function stop(Ticket $ticket): void
    {
        foreach ($ticket->pagerCalls()->current()->with('user')->get() as $call) {
            $call->update(['stopped_at' => now()]);

            if ($call->rings && $call->user->ntfy_topic && $call->user_id !== $ticket->acknowledged_by_id) {
                try {
                    $this->ntfy->tell($call->user->ntfy_topic, $ticket->number, $ticket->acknowledgedBy ? "{$ticket->acknowledgedBy->name} is on it." : 'This no longer needs you.');
                } catch (PagerException) {
                    // Their phone stops being rung either way.
                }
            }
        }
    }
}

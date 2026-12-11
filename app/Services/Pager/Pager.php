<?php

namespace App\Services\Pager;

use App\Enums\Severity;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Models\PagerCall;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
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

/** Reaches whoever is on call (and optionally the ticket's assignee/team) about an urgent ticket, one way after another in the order set in Settings, until someone acknowledges it. */
class Pager
{
    /** Default hours before giving up when nobody answers. */
    private const GIVE_UP_HOURS = 4;

    /** The ways the pager can reach someone, as people see them. */
    public const CHANNELS = ['web' => 'web notification', 'ntfy' => 'phone app (ntfy)', 'telegram' => 'Telegram message', 'sms' => 'text message', 'email' => 'email'];

    /** Who gets paged first before escalating to supervisors. */
    public const AUDIENCES = [
        'on_call' => 'Whoever is on call',
        'assignee_and_on_call' => 'Ticket assignee and whoever is on call',
        'team_and_on_call' => 'Ticket team, assignee, and whoever is on call',
    ];

    /** How automated LibreNMS alerts trigger the pager. */
    public const LIBRENMS_MODES = [
        'all' => 'Same as other tickets',
        's1_only' => 'Total outages (S1) only',
        'off' => 'Never page phones',
    ];

    /** The ways that make a sound on a phone. */
    private const WAKING = ['ntfy', 'telegram', 'sms'];

    /** Every minute at first, then every 5: ntfy's free service allows 250 messages a day. */
    private const QUICK_RINGS = 5;

    public function __construct(private Ntfy $ntfy, private OnCall $onCall, private TelegramChannel $telegram) {}

    public static function enabled(): bool
    {
        return (bool) config('support.pager.enabled');
    }

    public static function giveUpHours(): int
    {
        return max(1, (int) config('support.pager.give_up_hours', self::GIVE_UP_HOURS));
    }

    public static function isWaiting(Ticket $ticket): bool
    {
        if (! self::enabled()) {
            return false;
        }

        if ($ticket->source === TicketSource::LibreNms) {
            $mode = config('support.pager.librenms', 'all');

            if ($mode === 'off' || ($mode === 's1_only' && $ticket->severity !== Severity::S1)) {
                return false;
            }
        }

        return ($ticket->severity === Severity::S1 || ($ticket->severity === Severity::S2 && config('support.pager.partial')))
            && $ticket->urgent_since?->gt(now()->subHours(self::giveUpHours()))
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
            ->where(fn (Builder $q) => $q->active()->whereNull('acknowledged_at')->where('urgent_since', '>', now()->subHours(self::giveUpHours())))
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
        $this->notifyTeamGroup($ticket);

        $responders = $this->firstResponders($ticket);
        $reached = $this->ringAll($ticket, $responders);

        if (! $reached || $ticket->urgent_since->lte(now()->subMinutes((int) config('support.pager.escalate_minutes')))) {
            $this->ringAll($ticket, $this->onCall->supervisors());
        }
    }

    /** @return Collection<int, User> */
    private function firstResponders(Ticket $ticket): Collection
    {
        $people = $this->onCall->people();
        $audience = config('support.pager.audience', 'on_call');

        if (in_array($audience, ['assignee_and_on_call', 'team_and_on_call'], true)) {
            $ticket->loadMissing('assignee');

            if ($ticket->assignee?->isStaff() && $ticket->assignee->is_active) {
                $people = $people->prepend($ticket->assignee);
            }
        }

        if ($audience === 'team_and_on_call' && $ticket->team_id) {
            $ticket->loadMissing('team.users');
            $members = $ticket->team?->users->filter(fn (User $user): bool => $user->isStaff() && $user->is_active) ?? collect();
            $people = $people->merge($members);
        }

        return $people->unique('id')->values();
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

        $ticket->loadMissing(['telco', 'assignee', 'asset', 'site']);
        $location = collect([$ticket->asset?->traceName(), $ticket->site?->name])->filter()->implode(' · ');
        $message = collect([
            $ticket->telco->name,
            $ticket->subject,
            $location !== '' ? $location : null,
            $ticket->assignee ? "Assigned: {$ticket->assignee->name}" : null,
        ])->filter()->implode("\n");

        try {
            $this->ntfy->ring($person->ntfy_topic, "{$ticket->number}: {$ticket->severity->getLabel()}", $message, $this->buttons($ticket, $call));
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
            ['action' => 'http', 'label' => 'I\'m on it', 'method' => 'POST', 'url' => url(URL::temporarySignedRoute('pager.answer', now()->addHours(self::giveUpHours()), $call, absolute: false))],
            ['action' => 'view', 'label' => 'Open ticket', 'url' => url("/admin/tickets/{$ticket->id}")],
        ];
    }

    private function stop(Ticket $ticket): void
    {
        $hadCurrent = false;

        foreach ($ticket->pagerCalls()->current()->with('user')->get() as $call) {
            $hadCurrent = true;
            $call->update(['stopped_at' => now()]);

            if ($call->rings && $call->user->ntfy_topic && $call->user_id !== $ticket->acknowledged_by_id) {
                try {
                    $this->ntfy->tell($call->user->ntfy_topic, $ticket->number, $ticket->acknowledgedBy ? "{$ticket->acknowledgedBy->name} is on it." : 'This no longer needs you.');
                } catch (PagerException) {
                    // Their phone stops being rung either way.
                }
            }
        }

        if ($hadCurrent && $ticket->acknowledgedBy) {
            $this->notifyTeamGroupAcknowledged($ticket);
        }
    }

    /** Posts once per urgent incident to the ticket's team Telegram group (or the global NOC group). */
    private function notifyTeamGroup(Ticket $ticket): void
    {
        $chatId = $this->teamGroupChatId($ticket);

        if (! $chatId || ! $ticket->urgent_since || ! Cache::add("pager:group:{$ticket->id}:{$ticket->urgent_since->timestamp}", true, now()->addHours(self::giveUpHours()))) {
            return;
        }

        rescue(fn () => $this->telegram->sendToChat($chatId, (new PageAlert($ticket, 'telegram'))->toTelegram($ticket)));
    }

    private function notifyTeamGroupAcknowledged(Ticket $ticket): void
    {
        $chatId = $this->teamGroupChatId($ticket);
        $stamp = $ticket->urgent_since?->timestamp;

        if (! $chatId || ! $stamp || ! Cache::has("pager:group:{$ticket->id}:{$stamp}") || ! Cache::add("pager:group:ack:{$ticket->id}:{$stamp}", true, now()->addHours(self::giveUpHours()))) {
            return;
        }

        rescue(fn () => $this->telegram->sendToChat($chatId, "✅ {$ticket->acknowledgedBy->name} is on it: {$ticket->number} — {$ticket->subject}\n".url("/admin/tickets/{$ticket->id}")));
    }

    private function teamGroupChatId(Ticket $ticket): ?string
    {
        if (blank(config('services.telegram.bot_token'))) {
            return null;
        }

        $ticket->loadMissing('team');

        return $ticket->team?->telegram_chat_id ?: (config('services.telegram.group_chat_id') ?: null);
    }
}

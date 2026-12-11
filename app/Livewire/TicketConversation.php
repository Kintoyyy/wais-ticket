<?php

namespace App\Livewire;

use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Events\TicketSeen;
use App\Filament\Support\Attachments;
use App\Filament\Support\Improve;
use App\Filament\Support\IssueQuestions;
use App\Models\CannedReply;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TicketMessage;
use App\Models\TicketRead;
use App\Models\User;
use App\Services\Ai\Assistant;
use App\Services\Pager\Pager;
use App\Services\Tickets\TicketService;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** The thread and reply box, shared by staff and telcos. Model scopes decide what each can see. */
class TicketConversation extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    /** A longer pause than this shows the name and time again. */
    private const PAUSE_MINUTES = 5;

    #[Locked]
    public int $ticketId;

    public ?array $data = [];

    public ?int $replyToId = null;

    /** What the screen shows now, so it is only redrawn when that changes. */
    #[Locked]
    public string $drawn = '';

    public function mount(Ticket $record): void
    {
        $this->ticketId = $record->id;
        $this->ticket();
        $this->markAlertsRead();
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Attachments::field()->hiddenLabel()->imagePreviewHeight('120')->helperText(null)->extraFieldWrapperAttributes(['class' => 'wt-attach']),
            Textarea::make('body')->hiddenLabel()->placeholder('Write a reply')->rows(1)->autosize()->maxLength(20000)
                ->requiredWithout('attachments')->validationMessages(['required_without' => 'Write a message first.'])
                ->extraInputAttributes([
                    'x-on:paste' => 'paste($event)',
                    'x-on:keydown.enter' => 'enter($event)',
                    'x-on:keydown' => 'mentionKey($event)',
                    'x-on:input' => 'mentionCheck($event)',
                    'x-on:click' => 'mentionCheck($event)',
                ]),
        ]);
    }

    public function send(bool $internal = false): void
    {
        $ticket = $this->ticket();
        Gate::authorize('reply', $ticket);
        $user = auth()->user();
        $data = $this->form->getState();

        $message = app(TicketService::class)->reply(
            $ticket, $user, $data['body'] ?? 'Sent a file.', $internal,
            $user->isStaff() ? TicketSource::Staff : TicketSource::Portal,
            Attachments::from($data),
            replyToId: $this->replyToId,
        );

        $this->replyToId = null;
        $this->form->fill();

        if ($message->ticket_id !== $ticket->id) {
            Notification::make()->success()->title('This ticket was closed a while ago, so we opened a new one for you.')->send();
            $this->redirect(url(($user->isStaff() ? '/admin' : '/portal')."/tickets/{$message->ticket_id}"));

            return;
        }

        $this->dispatch('message-sent');
        $this->dispatch('ticket-updated');
    }

    public function startReply(int $messageId): void
    {
        $ticket = $this->ticket();
        Gate::authorize('reply', $ticket);

        $target = $ticket->messages()->whereNull('unsent_at')->find($messageId);

        if (! $target) {
            return;
        }

        $this->replyToId = $target->id;
        $this->dispatch('focus-reply');
    }

    public function cancelReply(): void
    {
        $this->replyToId = null;
    }

    public function unsendAction(): Action
    {
        return Action::make('unsend')
            ->requiresConfirmation()
            ->modalHeading('Unsend message?')
            ->modalDescription('This removes the message and any attached files for everyone in this conversation.')
            ->modalSubmitActionLabel('Unsend')
            ->color('danger')
            ->action(function (array $arguments): void {
                $ticket = $this->ticket();
                $message = $ticket->messages()->findOrFail((int) ($arguments['message'] ?? 0));

                app(TicketService::class)->unsend($message, auth()->user());

                if ($this->replyToId === $message->id) {
                    $this->replyToId = null;
                }

                $this->dispatch('ticket-updated');
            });
    }

    public function improveAction(): Action
    {
        return Improve::make(fn (): array => ['data.body', (string) ($this->data['body'] ?? '')], fn () => 'Message in a support ticket chat', about: fn (): array => [
            'what_belongs_in_it' => 'A chat message between a company and our support team about one problem. Short and friendly, like a chat rather than a letter: no greeting line or sign-off. Say what was done or found, and what happens next, if the text says.',
        ]);
    }

    public function insertReply(int $id): void
    {
        abort_unless(auth()->user()->isStaff(), 403);
        $this->resetErrorBag();
        $this->data['body'] = trim(($this->data['body'] ?? '')."\n".CannedReply::findOrFail($id)->body);
    }

    /** Checks for anything missed while the live connection was down. */
    public function check(): void
    {
        $ticket = $this->thread();
        $now = $this->version($ticket);

        if ($now === $this->drawn) {
            $this->skipRender();
        } elseif (Str::before($now, '|') !== Str::before($this->drawn, '|')) {
            $this->dispatch('ticket-updated');
        }
    }

    /** The messages are on their screen. */
    public function seen(): void
    {
        $this->skipRender();
        $ticket = $this->thread();
        $user = auth()->user();
        $already = $ticket->reads->where('user_id', $user->id)->pluck('message_id');
        // Nobody needs telling that they read their own words.
        $new = $ticket->messages->reject->isUnsent()->where('user_id', '!=', $user->id)->whereNotIn('id', $already);
        $isFirst = $this->reporterId($ticket) !== $user->id && ! $already->contains(0);

        TicketRead::insertOrIgnore($new->pluck('id')->when($isFirst, fn ($ids) => $ids->push(0))
            ->map(fn (int $id) => ['ticket_id' => $ticket->id, 'user_id' => $user->id, 'message_id' => $id, 'read_at' => now()])->values()->all());

        if ($isFirst || $new->isNotEmpty()) {
            TicketSeen::dispatch($ticket->id, ! $isFirst && $new->every->is_internal);
        }
    }

    /** Redraws the history when the surrounding page changes the ticket. */
    #[On('ticket-changed')]
    public function refreshThread(): void {}

    /** Someone else wrote or changed something. */
    public function live(): void
    {
        $this->dispatch('ticket-updated');
    }

    public function render(): View
    {
        $ticket = $this->thread()->loadMissing(['issueType', 'mergedInto', 'attachments', 'messages.attachments', 'messages.replyTo.user', 'events.user']);
        $this->drawn = $this->version($ticket);
        $receipts = $this->receipts($ticket);
        $mentionUsers = $this->mentionedUsers($ticket);

        return view('livewire.ticket-conversation', [
            'ticket' => $ticket,
            'timeline' => $this->timeline($ticket, $receipts, $mentionUsers),
            'receipt' => $receipts[0] ?? null,
            'people' => $this->people($ticket),
            'mentionables' => $this->mentionables($ticket),
            'replyTo' => $this->replyTarget($ticket),
            'answers' => IssueQuestions::answered($ticket->issueType, $ticket->answers),
            'files' => $ticket->attachments->whereNull('ticket_message_id'),
            'reportedBy' => $ticket->requester?->name ?? $ticket->contact_name ?? $ticket->createdBy?->name ?? 'LibreNMS',
            'staff' => $staff = auth()->user()->isStaff(),
            'replies' => $staff ? CannedReply::orderBy('title')->pluck('title', 'id') : collect(),
            'canImprove' => Assistant::improvesFor(auth()->user()),
            'channel' => "ticket.{$ticket->id}".($staff ? '.staff' : ''),
        ]);
    }

    private function ticket(): Ticket
    {
        $ticket = Ticket::findOrFail($this->ticketId);
        Gate::authorize('view', $ticket);

        return $ticket;
    }

    /** The ticket with what decides whether the screen is out of date. */
    private function thread(): Ticket
    {
        return $this->ticket()->load(['requester', 'createdBy', 'assignee', 'reads.user',
            // Ordered by ID so messages saved in the same second stay in sequence.
            'messages' => fn ($q) => $q->with('user')->orderBy('id'),
            'events' => fn ($q) => $q->orderBy('id')]);
    }

    /** Changes to the ticket, then who has seen it and who is around. */
    private function version(Ticket $ticket): string
    {
        return implode(',', [
            $ticket->messages->max('id'),
            $ticket->messages->max('updated_at')?->timestamp,
            $ticket->events->max('id'),
            $ticket->updated_at?->timestamp,
        ]).'|'.md5(json_encode([$this->receipts($ticket), $this->people($ticket)]));
    }

    private function reporterId(Ticket $ticket): ?int
    {
        return $ticket->requester_id ?? $ticket->created_by_id;
    }

    /** Are these the words of the reader's own side? */
    private function isOurs(?User $author): bool
    {
        return $author !== null && $author->isStaff() === auth()->user()->isStaff();
    }

    /**
     * Who has read our messages, each person shown once, at the newest one they read.
     *
     * @return array<int, string> by message ID
     */
    private function receipts(Ticket $ticket): array
    {
        $ours = $ticket->messages->reject->isUnsent()->filter(fn (TicketMessage $m) => $this->isOurs($m->user))->keyBy('id');
        $ids = $ours->keys()->when($this->isOurs($ticket->requester ?? $ticket->createdBy), fn ($ids) => $ids->prepend(0))->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $readers = $ticket->reads->whereIn('message_id', $ids)
            // Notes are only for colleagues; everything else is for the other side.
            ->filter(fn (TicketRead $read) => $read->user && $this->isOurs($read->user) === (bool) ($ours[$read->message_id]->is_internal ?? false))
            ->sortByDesc('message_id')->unique('user_id')->groupBy('message_id')
            ->map(fn ($reads) => 'Seen by '.$reads->sortBy('read_at')->map(fn (TicketRead $read) => $read->user->name.', '.$this->when($read->read_at))->implode(' · '));

        // Notes aren't sent to anyone.
        $sent = $ids->reject(fn (int $id) => $ours[$id]->is_internal ?? false)->last();

        return $readers->all() + ($sent === null ? [] : [$sent => 'Sent']);
    }

    private function when(Carbon $time): string
    {
        $time = $time->timezone(config('app.display_timezone'));

        return $time->format($time->isToday() ? 'g:i A' : 'M j, g:i A');
    }

    /**
     * Everyone else in the conversation, and whether they are here now.
     *
     * @return list<array{name: string, avatar: ?string, isOnline: bool, note: ?string}>
     */
    private function people(Ticket $ticket): array
    {
        return collect([$ticket->requester, $ticket->assignee])->concat($ticket->messages->pluck('user'))->filter()
            ->unique('id')->reject(fn (User $user) => $user->id === auth()->id() || $user->trashed() || ! $user->is_active)->take(6)
            ->map(fn (User $user) => [
                'name' => $user->name,
                'avatar' => $user->avatarUrl(),
                'isOnline' => $isOnline = $user->isOnline(),
                'note' => match (true) {
                    $isOnline => 'Online',
                    // Companies see whether we are here, not when each of us was last working.
                    ! auth()->user()->isStaff() && $user->isStaff() => 'Offline',
                    default => $user->last_seen_at ? 'Active '.$user->last_seen_at->diffForHumans() : 'Not here yet',
                },
            ])->values()->all();
    }

    /**
     * People the current user can @mention in the composer.
     *
     * @return list<array{id: int, name: string, avatar: ?string, group: string}>
     */
    private function mentionables(Ticket $ticket): array
    {
        return app(TicketService::class)->mentionableUsers($ticket, auth()->user())
            ->reject(fn (User $user) => $user->id === auth()->id())
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'avatar' => $user->avatarUrl(),
                'group' => $user->isStaff() ? 'Staff' : 'Company',
            ])->values()->all();
    }

    /** @return ?array{id: int, name: string, preview: string, internal: bool, unsent: bool} */
    private function replyTarget(Ticket $ticket): ?array
    {
        if ($this->replyToId === null) {
            return null;
        }

        $target = $ticket->messages->firstWhere('id', $this->replyToId);

        if (! $target || $target->isUnsent()) {
            $this->replyToId = null;

            return null;
        }

        return $this->quote($target);
    }

    /** @return Collection<int, User> */
    private function mentionedUsers(Ticket $ticket): Collection
    {
        $ids = $ticket->messages->pluck('mentions')->filter()->flatten()->unique()->values();

        return $ids->isNotEmpty()
            ? User::withTrashed()->whereIn('id', $ids)->get()->keyBy('id')
            : collect();
    }

    /**
     * Adds day headings, and shows who is speaking only when that changes.
     *
     * @param  array<int, string>  $receipts
     * @param  Collection<int, User>  $mentionUsers
     * @return list<array<string, mixed>>
     */
    private function timeline(Ticket $ticket, array $receipts, Collection $mentionUsers): array
    {
        $items = $ticket->messages->map(fn (TicketMessage $message) => $this->message($ticket, $message, $mentionUsers))->toBase()
            ->concat($ticket->events->where('type', '!=', 'created')->map(fn (TicketEvent $e) => ['key' => "e{$e->id}", 'at' => $e->created_at, 'event' => $this->describe($e)])->toBase())
            ->sortBy('at');
        $rows = [];
        $day = $previous = null;

        foreach ($items as $item) {
            $at = $item['at']->timezone(config('app.display_timezone'));

            if ($day !== $at->toDateString()) {
                $day = $at->toDateString();
                $rows[] = ['key' => "d{$day}", 'day' => $at->isToday() ? 'Today' : ($at->isYesterday() ? 'Yesterday' : $at->format('l, M j, Y'))];
                $previous = null;
            }

            $speaker = isset($item['event']) ? null : [$item['name'], $item['ours'], $item['internal']];
            $isSameSpeaker = $speaker && $previous && $previous['speaker'] === $speaker && $previous['at']->diffInMinutes($at) < self::PAUSE_MINUTES;
            $rows[] = [...$item, 'at' => $at, 'starts' => ! $isSameSpeaker, 'receipt' => $receipts[$item['id'] ?? ''] ?? null];
            $previous = ['speaker' => $speaker, 'at' => $at];
        }

        return $rows;
    }

    /**
     * @param  Collection<int, User>  $mentionUsers
     * @return array<string, mixed>
     */
    private function message(Ticket $ticket, TicketMessage $message, Collection $mentionUsers): array
    {
        $author = $message->user;
        $unsent = $message->isUnsent();
        $canAct = ! $unsent && $ticket->merged_into_id === null;

        return [
            'id' => $message->id, 'key' => "m{$message->id}", 'at' => $message->created_at,
            'ours' => $this->isOurs($author),
            'mine' => $author !== null && $author->id === auth()->id(),
            'avatar' => $author?->avatarUrl(),
            'name' => $author?->name ?? TicketSource::tryFrom($message->channel)?->getLabel() ?? 'System',
            'body' => $message->body,
            'bodyHtml' => $unsent ? null : $this->formatBody($message->body, $message->mentions ?? [], $mentionUsers),
            'internal' => $message->is_internal,
            'files' => $unsent ? collect() : $message->attachments,
            'unsent' => $unsent,
            'canReply' => $canAct,
            'canUnsend' => $canAct && $message->user_id === auth()->id(),
            'replyTo' => ! $unsent && $message->replyTo ? $this->quote($message->replyTo) : null,
            'recovered' => ! $unsent && $author === null && $message->channel === TicketSource::LibreNms->value && str_starts_with($message->body, 'LibreNMS: recovered'),
        ];
    }

    /** @return array{id: int, name: string, preview: string, internal: bool, unsent: bool} */
    private function quote(TicketMessage $target): array
    {
        $unsent = $target->isUnsent();

        return [
            'id' => $target->id,
            'name' => $target->user?->name ?? TicketSource::tryFrom($target->channel)?->getLabel() ?? 'System',
            'unsent' => $unsent,
            'internal' => (bool) $target->is_internal,
            'preview' => $unsent
                ? 'Message unsent'
                : (filled($target->body) ? str($target->body)->squish()->limit(120)->value() : 'Attachment'),
        ];
    }

    /**
     * Escapes the message body and wraps resolved @mentions in highlight spans.
     *
     * @param  list<int>  $mentionIds
     * @param  Collection<int, User>  $mentionUsers
     */
    private function formatBody(string $body, array $mentionIds, Collection $mentionUsers): HtmlString
    {
        $escaped = e($body);

        if ($mentionIds === []) {
            return new HtmlString($escaped);
        }

        $users = collect($mentionIds)
            ->map(fn ($id) => $mentionUsers->get($id))
            ->filter()
            ->sortByDesc(fn (User $u) => mb_strlen($u->name))
            ->values();

        if ($users->isEmpty()) {
            return new HtmlString($escaped);
        }

        $lookup = [];
        $patterns = [];

        foreach ($users as $user) {
            $escapedName = e($user->name);
            $lookup[mb_strtolower($escapedName)] = $user->id === auth()->id();
            $patterns[] = preg_quote($escapedName, '/');
        }

        $regex = '/(^|[\s(\[{\'".,;!?])@('.implode('|', $patterns).')(?=$|[\s)\]}\'".,;:!?])/iu';
        $formatted = preg_replace_callback($regex, function (array $matches) use ($lookup): string {
            $isMe = $lookup[mb_strtolower($matches[2])] ?? false;
            $class = $isMe ? 'wt-mention wt-mention-me' : 'wt-mention';

            return $matches[1].'<span class="'.$class.'">@'.$matches[2].'</span>';
        }, $escaped);

        return new HtmlString($formatted ?? $escaped);
    }

    /** Reading the ticket clears the alerts about it. */
    private function markAlertsRead(): void
    {
        $path = (auth()->user()->isStaff() ? '/admin' : '/portal')."/tickets/{$this->ticketId}";

        auth()->user()->unreadNotifications()->limit(200)->get()
            ->filter(fn ($n) => parse_url($n->data['actions'][0]['url'] ?? '', PHP_URL_PATH) === $path)->each->markAsRead();
    }

    private function statusLabel(string $value): string
    {
        $status = TicketStatus::tryFrom($value);

        return (auth()->user()->isStaff() ? $status?->getLabel() : $status?->portalLabel()) ?? 'unknown';
    }

    private function describe(TicketEvent $event): string
    {
        $who = $event->user?->name ?? 'System';
        $data = $event->data ?? [];

        return match ($event->type) {
            'status_changed' => "{$who} changed the status to ".$this->statusLabel($data['to'] ?? ''),
            'assigned' => empty($data['to']) ? "{$who} unassigned this ticket" : (empty($data['auto']) ? "{$who} assigned this to {$data['to']}" : "Automatically assigned to {$data['to']}"),
            'merged' => "{$who} merged {$data['from']} into this ticket",
            'rang' => 'Rang '.($data['who'] ?? 'someone').'\'s phone',
            'paged' => 'Sent '.($data['who'] ?? 'someone').' a '.(Pager::CHANNELS[$data['how'] ?? ''] ?? 'message'),
            'acknowledged' => "{$who} is on it",
            'rated' => "{$who} rated our help ".($data['stars'] ?? '?').' of 5',
            'details_changed' => "{$who} updated the details",
            default => "{$who}: ".str($event->type)->headline(),
        };
    }
}

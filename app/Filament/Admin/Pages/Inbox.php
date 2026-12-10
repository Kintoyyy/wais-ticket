<?php

namespace App\Filament\Admin\Pages;

use App\Enums\EmailStatus;
use App\Enums\TicketSource;
use App\Filament\Support\Attachments;
use App\Filament\Support\Improve;
use App\Filament\Support\SortEmail;
use App\Models\CannedReply;
use App\Models\InboundEmail;
use App\Models\TelcoContact;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Ai\Assistant;
use App\Services\Mail\InboundMail;
use App\Services\Mail\InboxException;
use App\Services\Mail\ResendInbox;
use App\Services\Tickets\TicketService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Cancel;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Throwable;

/** Reads and answers the emails people send us. Resend keeps them, so everyone sees the same inbox. */
class Inbox extends Page
{
    private const MAX_PEOPLE = 49;

    private const MAX_PAGES = 10;

    protected static ?string $slug = 'inbox';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-inbox';

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.inbox';

    #[Url(except: 'inbox')]
    public string $folder = 'inbox';

    #[Url]
    public ?string $thread = null;

    public string $search = '';

    public int $pages = 1;

    /** Conversations opened here, shown as read before Resend's list catches up. @var list<string> */
    #[Locked]
    public array $seen = [];

    /** Emails whose pictures they asked to see. @var list<string> */
    public array $pictures = [];

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** Changes after each email, so a double click sends it once. */
    #[Locked]
    public string $turn = '';

    /** What the screen shows now, so it is only redrawn when that changes. */
    #[Locked]
    public string $drawn = '';

    public static function canAccess(): bool
    {
        return auth()->user()?->isStaff() ?? false;
    }

    public static function getNavigationBadge(): ?string
    {
        return ResendInbox::isOn() && ($unread = (int) Cache::get('inbox.unread')) > 0 ? (string) $unread : null;
    }

    public function mount(): void
    {
        $this->turn = (string) Str::ulid();
        $this->form->fill();

        if ($this->thread) {
            $this->open($this->thread);
        }
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Attachments::field()->hiddenLabel()->imagePreviewHeight('120')->helperText(null)->extraFieldWrapperAttributes(['class' => 'wt-attach']),
            Textarea::make('body')->hiddenLabel()->placeholder('Write a reply')->rows(2)->autosize()->maxLength(20000)
                ->requiredWithout('attachments')->validationMessages(['required_without' => 'Write a message first.'])
                ->extraInputAttributes(['x-on:keydown.ctrl.enter.prevent' => '$wire.reply()', 'x-on:keydown.meta.enter.prevent' => '$wire.reply()']),
        ]);
    }

    public function open(string $thread): void
    {
        $isAnother = $thread !== $this->thread;
        $this->thread = Str::isUuid($thread) ? $thread : null;

        if ($isAnother) {
            $this->resetErrorBag();
            $this->form->fill();
            $this->pictures = [];
        }

        if (! $this->thread || ! ResendInbox::isOn()) {
            return;
        }

        // The list already says whether it is new, so there is no need to ask Resend.
        $row = collect($this->threads()['data'])->firstWhere('id', $this->thread);

        if ($row && ! $row['read'] && ! in_array($this->thread, $this->seen, true)) {
            $this->seen[] = $this->thread;
            $this->inbox()->markReadLater($this->thread);
            Cache::put('inbox.unread', max(0, (int) Cache::get('inbox.unread') - 1), now()->addHour());
        }
    }

    public function close(): void
    {
        $this->thread = null;
    }

    public function show(string $folder): void
    {
        $this->folder = isset(ResendInbox::FOLDERS[$folder]) ? $folder : 'inbox';
        $this->pages = 1;
        $this->thread = null;
    }

    public function updatedSearch(): void
    {
        $this->pages = 1;
    }

    public function more(): void
    {
        $this->pages = min($this->pages + 1, self::MAX_PAGES);
    }

    /** Redraws only when something arrived. */
    public function look(): void
    {
        if ($this->version($this->threads(), $this->emails()) === $this->drawn) {
            $this->skipRender();
        }
    }

    public function move(string $folder): void
    {
        abort_unless(in_array($folder, ['inbox', 'archive', 'spam', 'trash'], true), 404);

        if ($this->attempt(fn () => $this->inbox()->move($this->openThread(), $folder))) {
            Notification::make()->success()->title($folder === 'trash' ? 'Moved to Trash. Resend deletes it after 30 days.' : 'Moved to '.ResendInbox::FOLDERS[$folder])->send();
            $this->thread = null;
        }
    }

    public function markUnread(): void
    {
        if ($this->attempt(fn () => $this->inbox()->markRead($this->openThread(), false))) {
            $this->thread = null;
        }
    }

    public function showPictures(string $email): void
    {
        $this->pictures[] = $email;
    }

    public function insertReply(int $id): void
    {
        $this->resetErrorBag();
        $this->data['body'] = trim(($this->data['body'] ?? '')."\n".CannedReply::findOrFail($id)->body);
    }

    public function reply(bool $all = false): void
    {
        $thread = $this->openThread();
        $data = $this->form->getState();
        $files = Attachments::from($data);
        $body = $data['body'] ?? 'Sent a file.';
        $about = null;

        $isSent = $this->attempt(function () use ($thread, $all, $files, $body, &$about): void {
            $about = $this->answering($this->inbox()->emails($thread)) ?? throw new InboxException('There is nothing to reply to.');
            $this->inbox()->reply($thread, $about['id'], $this->signed($body), $all ? $this->others($about) : [], $files, $this->key([$thread, $about['id'], $all, $body, $files]));
        });

        if (! $isSent) {
            return;
        }

        $this->turn = (string) Str::ulid();
        $this->form->fill();
        $ticket = $this->ticket();
        $isAdded = $ticket && $this->addToTicket($ticket, $about, $all, $body, $files);
        $isAdded || $this->discard($files);

        Notification::make()->success()->title('Sent to '.$this->recipients($about)->implode(', '))->body($isAdded ? "Also added to {$ticket->number}." : null)->send();
        $this->dispatch('email-sent');
    }

    /** It doesn't need to be on a ticket. */
    public function ignore(): void
    {
        InboundEmail::where('thread_id', $this->openThread())->where('status', EmailStatus::Triage)->get()->each(app(InboundMail::class)->ignore(...));
    }

    public function improveAction(): Action
    {
        return Improve::make(fn (): array => ['data.body', (string) ($this->data['body'] ?? '')], fn () => 'Reply to an email', about: fn (): array => [
            'what_belongs_in_it' => 'An email reply from our support team. A short greeting, then the answer in short paragraphs. No sign-off, because the sender\'s name is added.',
        ]);
    }

    public function ticketAction(): Action
    {
        return SortEmail::openTicket(fn () => $this->emailToSort());
    }

    public function existingAction(): Action
    {
        return SortEmail::addToTicket(fn () => $this->emailToSort());
    }

    public function forwardAction(): Action
    {
        return Action::make('forward')->modalHeading('Forward this email')->modalSubmitActionLabel('Forward')
            ->schema([
                $this->people('to')->label('To')->required(),
                Textarea::make('note')->label('Message')->rows(4)->maxLength(20000)
                    ->aiGuide('A short note above an email being forwarded: why it is being sent and what the reader should do. No sign-off, because the sender\'s name is added.'),
            ])
            ->action(function (array $data, array $arguments): void {
                $thread = $this->openThread();
                $email = (string) ($arguments['email'] ?? '');
                abort_unless(Str::isUuid($email), 404);
                $isSent = $this->attempt(fn () => $this->inbox()->forward($thread, $email, $data['to'], filled($data['note'] ?? null) ? $this->signed($data['note']) : null, $this->key([$thread, $email, $data])));
                $isSent || throw new Halt;
                $this->turn = (string) Str::ulid();
                Notification::make()->success()->title('Forwarded')->send();
            });
    }

    public function composeAction(): Action
    {
        return Action::make('compose')->label('New email')->icon('heroicon-m-pencil-square')->slideOver()->visible(fn () => ResendInbox::isOn())
            ->modalHeading('New email')->modalSubmitActionLabel('Send')->closeModalByClickingAway(false)
            ->schema([
                $this->people('to')->label('To')->required(),
                $this->people('cc')->label('Copy to'),
                TextInput::make('subject')->required()->maxLength(255),
                Textarea::make('body')->label('Message')->required()->rows(10)->autosize()->maxLength(20000)
                    ->aiGuide('A new email from our support team. Start with a short greeting, then the message in short paragraphs. No sign-off, because the sender\'s name is added.'),
                Attachments::field('Files'),
            ])
            ->action(function (array $data): void {
                $files = Attachments::from($data);
                $cc = $data['cc'] ?? [];
                $isSent = $this->attempt(fn () => $this->inbox()->compose($data['to'], $cc, $data['subject'], $this->signed($data['body']), $files, $this->key([$data['to'], $cc, $data['subject'], $data['body'], $files])));
                $isSent || throw new Halt;
                $this->turn = (string) Str::ulid();
                $this->discard($files);
                Notification::make()->success()->title('Sent to '.implode(', ', $data['to']))->send();
            });
    }

    protected function getHeaderActions(): array
    {
        return [$this->composeAction()];
    }

    protected function getViewData(): array
    {
        if (! ResendInbox::isOn()) {
            return ['isOn' => false];
        }

        $threads = $this->threads();
        $emails = $this->emails();
        $this->drawn = $this->version($threads, $emails);
        $about = is_array($emails) ? $this->answering($emails) : null;
        $addresses = collect($threads['data'])->pluck('from')->push($about['from'] ?? null)->filter()->map(fn (string $from) => ResendInbox::person($from)[1])->unique()->values();

        return [
            'isOn' => true,
            'folders' => ResendInbox::FOLDERS,
            'threads' => $threads,
            'emails' => $emails,
            'companies' => $this->companies($addresses),
            'faces' => User::whereIn(DB::raw('lower(email)'), $addresses)->whereNotNull('avatar_path')->get()->mapWithKeys(fn (User $user) => [strtolower($user->email) => $user->avatarUrl()])->all(),
            'tickets' => InboundEmail::with('ticket')->whereIn('thread_id', array_column($threads['data'], 'id'))->whereNotNull('ticket_id')->orderBy('id')->get()->pluck('ticket', 'thread_id'),
            'ticket' => $this->thread ? $this->ticket() : null,
            'toSort' => $this->thread ? $this->waiting() : null,
            'about' => $about,
            'others' => $about ? $this->others($about) : [],
            'recipients' => $about ? $this->recipients($about)->implode(', ') : '',
            'subject' => is_array($emails) ? ($emails[0]['subject'] ?? null) ?: '(no subject)' : '',
            'canImprove' => Assistant::improvesFor(auth()->user()),
            'replies' => CannedReply::orderBy('title')->pluck('title', 'id'),
            'timezone' => config('app.display_timezone'),
        ];
    }

    /** The email as a page of its own, where nothing in it can run or report back. */
    public function page(array $email): string
    {
        $pictures = in_array($email['id'], $this->pictures, true) ? ' https:' : '';

        return '<!doctype html><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data:'.$pictures.'">'
            .'<meta name="referrer" content="no-referrer"><base target="_blank"><style>body{margin:0;font:15px/1.5 sans-serif;color:#1f2937;overflow-wrap:anywhere}img{max-width:100%;height:auto}table{max-width:100%}</style>'
            .Str::sanitizeHtml(mb_substr((string) $email['html'], 0, 400000));
    }

    public function when(string $time): string
    {
        $time = Carbon::parse($time)->timezone(config('app.display_timezone'));

        return $time->format(match (true) {
            $time->isToday() => 'g:i A',
            $time->isCurrentYear() => 'M j',
            default => 'M j, Y',
        });
    }

    private function inbox(): ResendInbox
    {
        return app(ResendInbox::class);
    }

    private function openThread(): string
    {
        abort_unless(static::canAccess() && $this->thread && Str::isUuid($this->thread), 404);

        return $this->thread;
    }

    /** @return array{data: list<array<string, mixed>>, has_more: bool, problem: ?string} */
    private function threads(): array
    {
        $found = ['data' => [], 'has_more' => false, 'problem' => null];
        $this->inbox()->prefetch(isset(ResendInbox::FOLDERS[$this->folder]) ? $this->folder : 'inbox', $this->search, $this->thread && Str::isUuid($this->thread) ? $this->thread : null);

        try {
            for ($page = 0; $page < min($this->pages, self::MAX_PAGES); $page++) {
                $next = $this->inbox()->threads(isset(ResendInbox::FOLDERS[$this->folder]) ? $this->folder : 'inbox', $this->search, $found['data'] ? end($found['data'])['id'] : null);
                $next['data'] = array_map(fn (array $row) => in_array($row['id'], $this->seen, true) ? [...$row, 'read' => true] : $row, $next['data']);
                $found = [...$found, 'data' => [...$found['data'], ...$next['data']], 'has_more' => $next['has_more']];

                if (! $next['has_more']) {
                    break;
                }
            }
        } catch (InboxException $e) {
            $found['problem'] = $e->getMessage();
        }

        return $found;
    }

    /** @return list<array<string, mixed>>|string|null the emails, or what went wrong */
    private function emails(): array|string|null
    {
        if (! $this->thread || ! Str::isUuid($this->thread)) {
            return null;
        }

        try {
            return $this->inbox()->emails($this->thread);
        } catch (InboxException $e) {
            return $e->getMessage();
        }
    }

    private function version(array $threads, array|string|null $emails): string
    {
        return md5(json_encode([$threads, $emails, $this->thread ? [$this->ticket()?->id, $this->waiting()?->id] : null]));
    }

    /** The email a reply goes to: the last one they sent us. */
    private function answering(array $emails): ?array
    {
        return collect($emails)->last(fn (array $email) => $email['direction'] === 'inbound') ?? collect($emails)->last();
    }

    /** @return Collection<int, string> who a reply goes to */
    private function recipients(array $email): Collection
    {
        $to = $email['direction'] === 'inbound' ? (($email['reply_to'] ?? []) ?: [$email['from']]) : $email['to'];

        return collect($to)->map(fn (string $address) => ResendInbox::person($address)[1]);
    }

    /** Everyone else on it. @return list<string> */
    private function others(array $email): array
    {
        $ours = array_map(strtolower(...), array_filter([config('support.email'), config('mail.from.address')]));

        return collect([...($email['direction'] === 'inbound' ? $email['to'] : []), ...($email['cc'] ?? [])])->map(fn (string $address) => ResendInbox::person($address)[1])
            ->diff($ours)->diff($this->recipients($email))->unique()->take(self::MAX_PEOPLE)->values()->all();
    }

    private function ticket(): ?Ticket
    {
        $ticket = InboundEmail::where('thread_id', $this->thread)->whereNotNull('ticket_id')->latest('id')->first()?->ticket;

        return $ticket?->mergedInto ?? $ticket;
    }

    private function waiting(): ?InboundEmail
    {
        return InboundEmail::where('thread_id', $this->thread)->where('status', EmailStatus::Triage)->latest('id')->first();
    }

    private function emailToSort(): InboundEmail
    {
        $thread = $this->openThread();
        $email = $this->waiting();

        $email || $this->attempt(function () use ($thread, &$email): void {
            $last = $this->answering($this->inbox()->emails($thread));
            $email = $last && $last['direction'] === 'inbound' ? app(InboundMail::class)->bringIn($this->inbox()->read($thread, $last)) : null;
        });

        if ($email?->status !== EmailStatus::Triage) {
            Notification::make()->warning()->title($email?->ticket_id ? 'This is already on a ticket' : 'This email could not be added to a ticket')->send();

            throw new Cancel;
        }

        return $email;
    }

    /** Their company sees it only if they wrote the email it answers. @param array<string, string> $files */
    private function addToTicket(Ticket $ticket, array $about, bool $all, string $body, array $files): bool
    {
        $to = $this->recipients($about);
        $sender = $about['direction'] === 'inbound' ? ResendInbox::person($about['from'])[1] : $to->first();
        $isTheirs = User::whereRaw('lower(email) = ?', [$sender])->where('telco_id', $ticket->telco_id)->where('is_active', true)->exists();
        $emailed = $to->concat($all ? $this->others($about) : [])->all();

        try {
            app(TicketService::class)->reply($ticket, auth()->user(), $isTheirs ? $body : 'Emailed '.implode(', ', $emailed).":\n\n{$body}", ! $isTheirs, TicketSource::Email, $files, $emailed);

            return true;
        } catch (Throwable $e) {
            report($e);
            Notification::make()->warning()->title("The email was sent, but could not be added to {$ticket->number}")->send();

            return false;
        }
    }

    /** @return array<string, string> company name by address */
    private function companies(Collection $addresses): array
    {
        $find = fn (string $model) => $model::with('telco')->whereNotNull('telco_id')->whereIn(DB::raw('lower(email)'), $addresses)->get()->mapWithKeys(fn ($person) => [strtolower($person->email) => $person->telco?->name]);

        return array_filter([...$find(TelcoContact::class), ...$find(User::class)]);
    }

    private function people(string $name): TagsInput
    {
        return TagsInput::make($name)->placeholder('name@example.com')->splitKeys([',', ' ', ';'])->nestedRecursiveRules(['email', 'max:255'])->rules(['max:'.intdiv(self::MAX_PEOPLE, 2)])
            ->suggestions(fn () => User::whereNotNull('telco_id')->where('is_active', true)->pluck('email')->concat(TelcoContact::whereNotNull('email')->pluck('email'))->unique()->sort()->values()->all());
    }

    /** Everything goes out from the support address, so it says which of us wrote it. */
    private function signed(string $body): string
    {
        return rtrim($body)."\n\n— ".auth()->user()->name."\n".config('app.name');
    }

    private function key(array $about): string
    {
        return sha1(json_encode([$this->turn, auth()->id(), $about]));
    }

    /** Resend has its own copy by now. @param array<string, string> $files */
    private function discard(array $files): void
    {
        Storage::disk(TicketService::ATTACHMENT_DISK)->delete(array_keys($files));
    }

    private function attempt(Closure $try): bool
    {
        try {
            $try();

            return true;
        } catch (InboxException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return false;
        }
    }
}

<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Filament\Admin\Clusters\SettingsCluster;
use App\Filament\Admin\Resources\TicketResource;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Mail\InboxException;
use App\Services\Mail\ResendInbox;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Shows outbound emails recorded by Resend grouped into conversation threads so admins can audit client and staff mail. */
class EmailAudit extends Page
{
    protected static ?string $cluster = SettingsCluster::class;

    protected static ?string $title = 'Email audit';

    protected static ?string $slug = 'email-audit';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-envelope-open';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.email-audit';

    public string $audience = 'all';

    public string $status = '';

    public string $search = '';

    public ?string $after = null;

    /** @var list<?string> */
    public array $history = [];

    public bool $hasMore = false;

    /** @var list<array<string, mixed>> */
    public array $rows = [];

    public ?string $error = null;

    public ?string $selectedThreadKey = null;

    /** @var list<string> */
    public array $expandedIds = [];

    /** @var array<string, array<string, mixed>> */
    public array $loadedEmails = [];

    /** @var array<string, string> */
    public array $emailErrors = [];

    public ?string $selectedError = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function getSubheading(): string
    {
        return 'Outbound emails sent through Resend, grouped into conversation threads by ticket or subject.';
    }

    public function mount(): void
    {
        $this->loadEmails();
    }

    public function refreshList(): void
    {
        $this->loadEmails(fresh: true);
    }

    public function nextPage(): void
    {
        $lastId = end($this->rows)['id'] ?? null;

        if (! $this->hasMore || ! $lastId) {
            return;
        }

        $this->history[] = $this->after;
        $this->after = $lastId;
        $this->closeInspector();
        $this->loadEmails();
    }

    public function previousPage(): void
    {
        if ($this->history === []) {
            return;
        }

        $this->after = array_pop($this->history);
        $this->closeInspector();
        $this->loadEmails();
    }

    /** Opens a conversation thread and loads its newest email by default. */
    public function openThread(string $threadKey): void
    {
        $this->selectedError = null;
        $this->emailErrors = [];
        $thread = $this->findThread($threadKey);

        if (! $thread) {
            $this->closeInspector();

            return;
        }

        $this->selectedThreadKey = $threadKey;
        $latestId = end($thread['messages'])['id'] ?? null;
        $this->expandedIds = $latestId ? [$latestId] : [];

        if ($latestId) {
            $this->fetchEmailBody($latestId);
        }
    }

    /** Toggles an individual email inside the open thread, loading its body on demand. */
    public function toggleEmail(string $id): void
    {
        if (in_array($id, $this->expandedIds, true)) {
            $this->expandedIds = array_values(array_diff($this->expandedIds, [$id]));

            return;
        }

        $this->expandedIds[] = $id;
        $this->fetchEmailBody($id);
    }

    /** Expands and loads every email in the open thread. */
    public function expandAllInThread(): void
    {
        $thread = $this->selectedThread();

        if (! $thread) {
            return;
        }

        foreach ($thread['messages'] as $message) {
            $id = $message['id'];

            if (! in_array($id, $this->expandedIds, true)) {
                $this->expandedIds[] = $id;
            }

            $this->fetchEmailBody($id);
        }
    }

    /** Collapses every email in the open thread except the newest one. */
    public function collapseThread(): void
    {
        $thread = $this->selectedThread();

        if (! $thread) {
            return;
        }

        $latestId = end($thread['messages'])['id'] ?? null;
        $this->expandedIds = $latestId ? [$latestId] : [];
    }

    /** Opens the thread containing the given email ID and expands that specific email. */
    public function inspect(string $id): void
    {
        $this->selectedError = null;
        $this->emailErrors = [];

        $row = collect($this->rows)->firstWhere('id', $id);
        $this->selectedThreadKey = $row['thread_key'] ?? "single:{$id}";
        $this->expandedIds = [$id];

        $this->fetchEmailBody($id);
    }

    public function closeInspector(): void
    {
        $this->selectedThreadKey = null;
        $this->expandedIds = [];
        $this->emailErrors = [];
        $this->selectedError = null;
    }

    /** @return list<array<string, mixed>> */
    public function filteredRows(): array
    {
        $needle = mb_strtolower(trim($this->search));

        return array_values(array_filter($this->rows, function (array $row) use ($needle): bool {
            if ($this->audience !== 'all' && $row['audience'] !== $this->audience) {
                return false;
            }

            if ($this->status !== '' && $row['status'] !== $this->status) {
                return false;
            }

            if ($needle !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    $row['to_display'],
                    $row['from_display'],
                    $row['subject'],
                    $row['ticket_number'] ?? '',
                    $row['company'] ?? '',
                    $row['recipient_name'] ?? '',
                ]));

                return str_contains($haystack, $needle);
            }

            return true;
        }));
    }

    /**
     * Groups the currently filtered emails into conversation threads, newest activity first.
     *
     * @return list<array<string, mixed>>
     */
    public function threads(): array
    {
        return $this->groupRows($this->filteredRows());
    }

    /** @return ?array<string, mixed> */
    public function selectedThread(): ?array
    {
        if ($this->selectedThreadKey === null) {
            return null;
        }

        $thread = $this->findThread($this->selectedThreadKey);

        if ($thread) {
            return $thread;
        }

        // Direct inspect() of an ID not present in the current rows list.
        if (str_starts_with($this->selectedThreadKey, 'single:')) {
            $id = substr($this->selectedThreadKey, 7);
            $loaded = $this->loadedEmails[$id] ?? null;

            if ($loaded) {
                return [
                    'key' => $this->selectedThreadKey,
                    'subject' => $loaded['subject'],
                    'ticket_number' => null,
                    'ticket_url' => null,
                    'count' => 1,
                    'recipients' => $loaded['to'],
                    'company' => null,
                    'recipient_name' => null,
                    'audiences' => ['other'],
                    'status_label' => $loaded['status_label'],
                    'status_color' => $loaded['status_color'],
                    'has_issue' => in_array($loaded['status_color'], ['danger', 'warning'], true),
                    'sent_human' => '',
                    'sent_exact' => $loaded['sent_at'],
                    'messages' => [[
                        'id' => $loaded['id'],
                        'from_display' => $loaded['from'],
                        'to_display' => implode(', ', $loaded['to']),
                        'subject' => $loaded['subject'],
                        'status_label' => $loaded['status_label'],
                        'status_color' => $loaded['status_color'],
                        'audience' => 'other',
                        'company' => null,
                        'recipient_name' => null,
                        'sent_human' => '',
                        'sent_exact' => $loaded['sent_at'],
                    ]],
                ];
            }
        }

        return null;
    }

    /** @return array{all: int, client: int, staff: int, other: int} */
    public function counts(): array
    {
        $counts = ['all' => count($this->rows), 'client' => 0, 'staff' => 0, 'other' => 0];

        foreach ($this->rows as $row) {
            $counts[$row['audience']]++;
        }

        return $counts;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')->label('Refresh')->icon('heroicon-m-arrow-path')->color('gray')
                ->visible(fn (): bool => ResendInbox::hasKey())
                ->action(fn () => $this->refreshList()),
            Action::make('resend')->label('Open in Resend')->icon('heroicon-m-arrow-top-right-on-square')->iconPosition('after')->color('gray')
                ->visible(fn (): bool => ResendInbox::hasKey())
                ->url('https://resend.com/emails', shouldOpenInNewTab: true),
            Action::make('emailSettings')->label('Set up Resend')->url(EmailSettings::getUrl())
                ->visible(fn (): bool => ! ResendInbox::hasKey()),
        ];
    }

    private function findThread(string $threadKey): ?array
    {
        foreach ($this->groupRows($this->filteredRows()) as $thread) {
            if ($thread['key'] === $threadKey) {
                return $thread;
            }
        }

        foreach ($this->groupRows($this->rows) as $thread) {
            if ($thread['key'] === $threadKey) {
                return $thread;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function groupRows(array $rows): array
    {
        $grouped = [];

        foreach ($rows as $row) {
            $key = $row['thread_key'];
            $grouped[$key][] = $row;
        }

        $ticketNumbers = collect($rows)->pluck('ticket_number')->filter()->unique()->values();
        $tickets = $ticketNumbers->isNotEmpty()
            ? Ticket::withoutGlobalScopes()->whereIn('number', $ticketNumbers->all())->get(['id', 'number'])->keyBy('number')
            : collect();

        $threads = [];

        foreach ($grouped as $key => $messages) {
            // Resend returns newest first; reverse inside the thread so the conversation reads chronologically (oldest -> newest).
            $latest = $messages[0];
            $chronological = array_reverse($messages);
            $recipients = collect($messages)->pluck('to_display')->filter()->unique()->values()->all();
            $audiences = collect($messages)->pluck('audience')->unique()->values()->all();
            $problem = collect($messages)->first(fn (array $m): bool => in_array($m['status_color'], ['danger', 'warning'], true));
            $ticketNumber = $latest['ticket_number'] ?? null;
            $ticket = $ticketNumber ? $tickets->get($ticketNumber) : null;

            $threads[] = [
                'key' => $key,
                'subject' => $latest['subject'],
                'ticket_number' => $ticketNumber,
                'ticket_url' => $ticket ? TicketResource::getUrl('view', ['record' => $ticket]) : null,
                'count' => count($messages),
                'recipients' => $recipients,
                'company' => collect($messages)->pluck('company')->filter()->first(),
                'recipient_name' => collect($messages)->pluck('recipient_name')->filter()->first(),
                'audiences' => $audiences,
                'status_label' => ($problem ?? $latest)['status_label'],
                'status_color' => ($problem ?? $latest)['status_color'],
                'has_issue' => $problem !== null,
                'sent_human' => $latest['sent_human'],
                'sent_exact' => $latest['sent_exact'],
                'messages' => $chronological,
            ];
        }

        return $threads;
    }

    private function fetchEmailBody(string $id): void
    {
        if (isset($this->loadedEmails[$id])) {
            return;
        }

        try {
            $email = app(ResendInbox::class)->sentEmail($id);
            $event = strtolower((string) ($email['last_event'] ?? 'sent'));
            $created = filled($email['created_at'] ?? null)
                ? Carbon::parse($email['created_at'])->timezone(config('app.display_timezone', 'Asia/Manila'))
                : null;

            $this->loadedEmails[$id] = [
                'id' => $email['id'] ?? $id,
                'from' => (string) ($email['from'] ?? ''),
                'to' => array_values((array) ($email['to'] ?? [])),
                'cc' => array_values(array_filter((array) ($email['cc'] ?? []))),
                'bcc' => array_values(array_filter((array) ($email['bcc'] ?? []))),
                'subject' => (string) ($email['subject'] ?? '(no subject)'),
                'status_label' => self::statusLabel($event),
                'status_color' => self::statusColor($event),
                'sent_at' => $created?->format('M j, Y, g:i A') ?? '',
                'html' => is_string($email['html'] ?? null) ? $email['html'] : null,
                'text' => is_string($email['text'] ?? null) ? $email['text'] : null,
                'resend_url' => 'https://resend.com/emails/'.urlencode((string) ($email['id'] ?? $id)),
            ];
            unset($this->emailErrors[$id]);
        } catch (InboxException $e) {
            $this->emailErrors[$id] = $e->getMessage();
            $this->selectedError = $e->getMessage();
        }
    }

    private function loadEmails(bool $fresh = false): void
    {
        $this->error = null;
        $this->rows = [];
        $this->hasMore = false;

        if (! ResendInbox::hasKey()) {
            return;
        }

        try {
            $page = app(ResendInbox::class)->sentEmails(after: $this->after, limit: 50, fresh: $fresh);
        } catch (InboxException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $items = $page['data'];
        $this->hasMore = $page['has_more'];

        $addresses = collect($items)
            ->flatMap(fn (array $item): array => (array) ($item['to'] ?? []))
            ->map(fn (mixed $address): string => ResendInbox::person((string) $address)[1])
            ->filter()
            ->unique()
            ->values();

        $users = $addresses->isEmpty()
            ? collect()
            : User::withTrashed()->with('telco')->whereIn('email', $addresses->all())->get()
                ->keyBy(fn (User $user): string => strtolower($user->email));

        $tz = config('app.display_timezone', 'Asia/Manila');

        $this->rows = array_map(function (array $item) use ($users, $tz): array {
            $to = array_values(array_map(fn (mixed $a): string => (string) $a, (array) ($item['to'] ?? [])));
            $matched = collect($to)->map(fn (string $a): ?User => $users->get(ResendInbox::person($a)[1]))->filter();
            $clientUser = $matched->first(fn (User $u): bool => $u->telco_id !== null);
            $staffUser = $matched->first(fn (User $u): bool => $u->telco_id === null);

            $audience = match (true) {
                $clientUser !== null => 'client',
                $staffUser !== null => 'staff',
                default => 'other',
            };

            $event = strtolower((string) ($item['last_event'] ?? 'sent'));
            $created = filled($item['created_at'] ?? null) ? Carbon::parse($item['created_at'])->timezone($tz) : null;
            $subject = (string) ($item['subject'] ?? '(no subject)');
            $ticketNumber = self::extractTicketNumber($subject);
            $primaryTo = ResendInbox::person($to[0] ?? '')[1];

            return [
                'id' => (string) ($item['id'] ?? ''),
                'thread_key' => self::threadKey($subject, $ticketNumber, $primaryTo),
                'ticket_number' => $ticketNumber,
                'from_display' => (string) ($item['from'] ?? ''),
                'to_display' => implode(', ', $to),
                'subject' => $subject,
                'status' => $event,
                'status_label' => self::statusLabel($event),
                'status_color' => self::statusColor($event),
                'audience' => $audience,
                'company' => $clientUser?->telco?->name,
                'recipient_name' => ($clientUser ?? $staffUser)?->name,
                'sent_human' => $created?->diffForHumans() ?? '',
                'sent_exact' => $created?->format('M j, Y, g:i A') ?? '',
            ];
        }, $items);
    }

    private static function extractTicketNumber(string $subject): ?string
    {
        if (preg_match('/\b(WT-\d+)\b/i', $subject, $matches) === 1) {
            return strtoupper($matches[1]);
        }

        return null;
    }

    private static function threadKey(string $subject, ?string $ticketNumber, string $primaryTo): string
    {
        if ($ticketNumber !== null) {
            return "ticket:{$ticketNumber}";
        }

        $normalized = mb_strtolower(trim((string) preg_replace('/^(?:(?:re|fwd|fw)\s*:\s*)+/i', '', $subject)));

        return 'subject:'.md5($normalized.'|'.$primaryTo);
    }

    private static function statusLabel(string $event): string
    {
        return match ($event) {
            'delivery_delayed' => 'Delayed',
            default => Str::of($event)->replace('_', ' ')->ucfirst()->value(),
        };
    }

    private static function statusColor(string $event): string
    {
        return match ($event) {
            'delivered', 'opened', 'clicked' => 'success',
            'sent', 'queued', 'scheduled' => 'info',
            'delivery_delayed' => 'warning',
            'bounced', 'complained', 'failed', 'suppressed', 'canceled' => 'danger',
            default => 'gray',
        };
    }
}

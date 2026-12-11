<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Filament\Admin\Clusters\SettingsCluster;
use App\Models\User;
use App\Services\Mail\InboxException;
use App\Services\Mail\ResendInbox;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Shows outbound emails recorded by Resend so admins can audit what is being sent to clients and staff. */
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

    /** @var ?array<string, mixed> */
    public ?array $selected = null;

    public ?string $selectedError = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function getSubheading(): string
    {
        return 'Outbound emails sent through Resend, tagged by whether they went to clients or staff.';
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
        $this->selected = null;
        $this->loadEmails();
    }

    public function previousPage(): void
    {
        if ($this->history === []) {
            return;
        }

        $this->after = array_pop($this->history);
        $this->selected = null;
        $this->loadEmails();
    }

    public function inspect(string $id): void
    {
        $this->selected = null;
        $this->selectedError = null;

        try {
            $email = app(ResendInbox::class)->sentEmail($id);
            $event = strtolower((string) ($email['last_event'] ?? 'sent'));
            $created = filled($email['created_at'] ?? null)
                ? Carbon::parse($email['created_at'])->timezone(config('app.display_timezone', 'Asia/Manila'))
                : null;

            $this->selected = [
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
        } catch (InboxException $e) {
            $this->selectedError = $e->getMessage();
        }
    }

    public function closeInspector(): void
    {
        $this->selected = null;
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
                    $row['subject'],
                    $row['company'] ?? '',
                    $row['recipient_name'] ?? '',
                ]));

                return str_contains($haystack, $needle);
            }

            return true;
        }));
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

            return [
                'id' => (string) ($item['id'] ?? ''),
                'to_display' => implode(', ', $to),
                'subject' => (string) ($item['subject'] ?? '(no subject)'),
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

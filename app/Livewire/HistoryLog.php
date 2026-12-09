<?php

namespace App\Livewire;

use App\Enums\OutageStatus;
use App\Filament\Admin\Resources\AssetResource;
use App\Filament\Admin\Resources\OutageResource;
use App\Filament\Admin\Resources\TicketResource;
use App\Models\Asset;
use App\Models\Telco;
use App\Services\Reports\MonthlyReports;
use App\Services\Support\History;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

/** The history of one company, or of one device. Staff only. */
class HistoryLog extends Component
{
    use WithoutUrlPagination, WithPagination;

    #[Locked]
    public ?int $telcoId = null;

    #[Locked]
    public ?int $assetId = null;

    public string $kind = '';

    public string $search = '';

    public string $from = '';

    public string $until = '';

    public function mount(Model $record): void
    {
        $record instanceof Asset ? $this->assetId = $record->id : $this->telcoId = $record->id;
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function clear(): void
    {
        $this->reset('kind', 'search', 'from', 'until');
        $this->resetPage();
    }

    public function render(History $history): View
    {
        abort_unless(auth()->user()?->isStaff(), 403);
        $for = $this->assetId ? Asset::findOrFail($this->assetId) : Telco::findOrFail($this->telcoId);

        return view('livewire.history-log', [
            'entries' => $history->page($for, ['kind' => $this->kind, 'search' => $this->search, 'from' => $this->from, 'until' => $this->until])->through($this->describe(...)),
            'kinds' => $this->assetId ? array_diff_key(History::KINDS, ['maintenance' => 1]) : History::KINDS,
            'filtered' => ($this->kind.$this->search.$this->from.$this->until) !== '',
        ]);
    }

    /**
     * @param  array{kind: string, at: CarbonInterface, record: Model}  $entry
     * @return array{key: string, at: CarbonInterface, badge: string, color: string, title: string, url: ?string, device: ?Asset, librenmsUrl: ?string, facts: string, note: ?string}
     */
    private function describe(array $entry): array
    {
        ['kind' => $kind, 'at' => $at, 'record' => $r] = $entry;
        $ticketUrl = fn ($id) => $id ? TicketResource::getUrl('view', ['record' => $id]) : null;

        $details = match ($kind) {
            'ticket' => [
                'badge' => 'Ticket', 'color' => $r->status->isActive() ? 'warning' : 'success', 'title' => "{$r->number} · {$r->subject}", 'url' => $ticketUrl($r->id), 'device' => $r->asset,
                'facts' => [$r->issueType?->name, strtoupper($r->severity->value), $r->assignee?->name,
                    $r->status->isActive() ? "Still open: {$r->status->getLabel()}" : trim($r->close_reason?->getLabel().' '.$this->took($r->created_at, $r->resolved_at, 'after'))],
                'note' => $r->resolution ?? $r->outage?->root_cause,
            ],
            'alert' => [
                'badge' => 'Alert', 'color' => $r->severity === 'critical' ? 'danger' : 'warning', 'title' => $r->rule_name ?? 'Alert', 'url' => null, 'device' => $r->asset,
                'facts' => [ucfirst($r->severity), $r->cleared_at ? $this->took($r->raised_at, $r->cleared_at, 'Lasted') : 'Still going'],
                'ticket' => $r->ticket, 'note' => null,
            ],
            'outage' => [
                'badge' => 'Outage', 'color' => 'danger', 'title' => $r->title, 'url' => OutageResource::getUrl('view', ['record' => $r]), 'device' => null,
                'facts' => [$r->status === OutageStatus::Resolved ? 'Resolved '.$this->took($r->created_at, $r->resolved_at, 'after') : $r->status->getLabel()],
                'note' => $r->root_cause,
            ],
            'change' => [
                'badge' => 'Change', 'color' => 'info', 'title' => $r->title, 'url' => $ticketUrl($r->ticket_id), 'device' => $r->ticket?->asset,
                'facts' => [ucfirst($r->risk).' risk', $r->decided_by_name ? "Approved by {$r->decided_by_name}" : 'Approved'],
                'ticket' => $r->ticket, 'note' => null,
            ],
            'maintenance' => [
                'badge' => 'Maintenance', 'color' => 'gray', 'title' => $r->title, 'url' => null, 'device' => null,
                'facts' => [$this->took($r->starts_at, $r->ends_at, 'Planned for'), $r->approved_by ? "Approved by {$r->approved_by}" : null],
                'note' => $r->details,
            ],
        };

        return [
            ...$details,
            'key' => "{$kind}-{$r->getKey()}",
            'at' => $at,
            'facts' => implode(' · ', array_filter($details['facts'])),
            'deviceUrl' => ! $this->assetId && $details['device'] ? AssetResource::getUrl('view', ['record' => $details['device']]) : null,
            'ticket' => $details['ticket'] ?? null,
            'librenmsUrl' => $kind === 'alert' ? $r->librenmsUrl('alerts') : $details['device']?->librenmsUrl(),
            'ticketUrl' => $ticketUrl(($details['ticket'] ?? null)?->id),
        ];
    }

    private function took(?CarbonInterface $start, ?CarbonInterface $end, string $word): string
    {
        return $start && $end ? $word.' '.MonthlyReports::duration((int) $start->diffInMinutes($end)) : '';
    }
}

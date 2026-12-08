<?php

namespace App\Filament\Admin\Widgets;

use App\Models\AiNote;
use App\Models\Asset;
use App\Models\Telco;
use App\Services\Ai\Assistant;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Artisan;

/** What the AI's latest check of each company's devices found. */
class DeviceCheck extends Widget
{
    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.device-check';

    /** Older answers say little about today. */
    private const FRESH_DAYS = 3;

    public static function canView(): bool
    {
        return Assistant::enabled() && (auth()->user()?->isStaff() ?? false);
    }

    public function checkAll(): void
    {
        abort_unless(self::canView() && auth()->user()->isSupervisor(), 403);
        Artisan::call('devices:check');
    }

    protected function getViewData(): array
    {
        $latest = AiNote::where('subject_type', (new Telco)->getMorphClass())->where('created_at', '>=', now()->subDays(self::FRESH_DAYS));
        $ids = (clone $latest)->where('state', AiNote::READY)->groupBy('subject_id')->selectRaw('max(id) as id');
        $answers = AiNote::whereIn('id', $ids)->whereIn('subject_id', Telco::where('is_active', true)->select('id'))->with('subject')->get();
        $found = $answers->flatMap(fn (AiNote $note) => array_map(fn (array $device) => [...$device, 'telco' => $note->subject], $note->result['devices']));

        return [
            'found' => $found->sortBy(fn (array $device) => $device['status'] === 'problem' ? 0 : 1)->values(),
            'assets' => Asset::findMany($found->pluck('id'))->keyBy('id'),
            'checkedAt' => $answers->max('created_at'),
            'isPending' => (clone $latest)->where('state', AiNote::PENDING)->get()->contains->isPending(),
        ];
    }
}

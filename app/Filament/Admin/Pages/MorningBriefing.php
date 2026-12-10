<?php

namespace App\Filament\Admin\Pages;

use App\Services\Ai\Assistant;
use App\Services\Ai\Briefing;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** Today's briefing for whoever is reading, and their switch for getting it each working morning. */
class MorningBriefing extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-sun';

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    protected static ?int $navigationSort = 0;

    protected static ?string $slug = 'briefing';

    protected static ?string $title = 'Morning briefing';

    protected string $view = 'filament.morning-briefing';

    public static function canAccess(): bool
    {
        return auth()->user()?->isStaff() ?? false;
    }

    public function getSubheading(): string
    {
        $at = Carbon::createFromTimeString(config('support.briefing.at'))->format('g:i A');

        return auth()->user()->morning_briefing
            ? "Sent to you each working day at {$at}, by email".(auth()->user()->telegram_chat_id ? ' and Telegram' : '').'.'
            : "Your tickets, how the networks are and what changed, each working day at {$at}. Turn it on to get it by email.";
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('write')->label(fn () => $this->briefing() ? 'Write it again' : 'Write it now')->icon('heroicon-m-arrow-path')->color('gray')
                ->action(function (Briefing $briefing): void {
                    $result = $briefing->for(auth()->user(), fresh: true);
                    Notification::make()->success()->title('Up to date')->body($result['ai_error'] ? "Without the AI summary: {$result['ai_error']}" : null)->send();
                }),
            Action::make('turnOn')->label('Send it to me each morning')->icon('heroicon-m-bell')
                ->visible(fn () => ! auth()->user()->morning_briefing)
                ->action(fn () => $this->setSending(true)),
            Action::make('turnOff')->label('Stop sending it')->icon('heroicon-m-bell-slash')->color('gray')
                ->visible(fn () => auth()->user()->morning_briefing)
                ->action(fn () => $this->setSending(false)),
        ];
    }

    private function setSending(bool $on): void
    {
        auth()->user()->update(['morning_briefing' => $on]);
        Notification::make()->success()->title($on ? 'You will get it each working morning' : 'Stopped')->send();
    }

    /** @return array<string, mixed>|null */
    private function briefing(): ?array
    {
        $cached = Cache::get('briefing.'.auth()->id().'.'.Briefing::today()->toDateString());

        return is_array($cached) ? $cached : null;
    }

    protected function getViewData(): array
    {
        return ['briefing' => $this->briefing(), 'aiOn' => Assistant::enabled()];
    }
}

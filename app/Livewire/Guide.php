<?php

namespace App\Livewire;

use App\Filament\Admin\Clusters\SettingsCluster;
use App\Filament\Admin\Pages\ShiftHandover;
use App\Filament\Admin\Resources\TelcoResource;
use App\Filament\Admin\Resources\TicketResource;
use App\Filament\Admin\Resources\UserResource;
use App\Filament\Portal\Pages\SharedNotes;
use App\Filament\Portal\Resources\PersonResource;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/** Shows someone around, the first time they sign in or whenever they ask. */
class Guide extends Component
{
    /** Where the guide points things out. */
    public static function shouldShow(): bool
    {
        $user = auth()->user();

        return $user?->canUseApp() === true
            && request()->routeIs($user->isStaff() ? 'filament.admin.pages.dashboard' : 'filament.portal.resources.tickets.index')
            && ($user->guide_seen_at === null || request()->boolean('guide'));
    }

    public static function url(): string
    {
        return auth()->user()->isStaff()
            ? route('filament.admin.pages.dashboard', ['guide' => 1])
            : route('filament.portal.resources.tickets.index', ['guide' => 1]);
    }

    #[Renderless]
    public function finish(): void
    {
        abort_unless(auth()->check(), 403);
        auth()->user()->forceFill(['guide_seen_at' => now()])->saveQuietly();
    }

    public function render(): View
    {
        $user = auth()->user();

        return view('livewire.guide', ['steps' => array_values(array_filter($user->isStaff() ? $this->staffSteps($user) : $this->companySteps($user)))]);
    }

    /** @return list<array<string, string>|null> */
    private function staffSteps(User $user): array
    {
        $tickets = $this->menu(TicketResource::getUrl('index', panel: 'admin'));

        return [
            $this->welcome($user, 'This guide shows you how to handle tickets. It takes about a minute.'),
            ['title' => 'Tickets', 'text' => 'Every company\'s problems are here. The number is how many are assigned to you.', 'target' => $tickets],
            ['title' => 'New tickets', 'text' => 'Nobody has started on these. Open one and press "Assign to me" to take it.', 'heading' => 'New tickets'],
            ['title' => 'Your tickets', 'text' => 'These are assigned to you. "They replied" means the company is waiting for you.', 'heading' => 'Assigned to me'],
            ['title' => 'Answering a ticket', 'text' => 'Press "Reply to company" to answer them. Press "Internal note" for something only our team should see.', 'picture' => 'staff'],
            ['title' => 'Calls and chats', 'text' => 'When a company calls or messages you, open Tickets and press "Log a ticket" so it isn\'t lost.', 'target' => $tickets],
            ['title' => 'Companies', 'text' => 'Each company\'s contacts, notes, devices and past problems.', 'target' => $this->menu(TelcoResource::getUrl('index', panel: 'admin'))],
            ['title' => 'Shift handover', 'text' => 'Check this when your shift starts. It lists what still needs attention.', 'target' => $this->menu(ShiftHandover::getUrl(panel: 'admin'))],
            $user->isAdmin() ? ['title' => 'People', 'text' => 'Add your team and each company\'s staff. You get a temporary password to give them.', 'target' => $this->menu(UserResource::getUrl('index', panel: 'admin'))] : null,
            $user->isAdmin() ? ['title' => 'Settings', 'text' => 'Email, AI, alerts, ticket rules and more. System check, in here, shows what still needs setting up.', 'target' => $this->menu(SettingsCluster::getUrl(panel: 'admin'))] : null,
            ...$this->lastSteps('New tickets and replies show up here.'),
        ];
    }

    /** @return list<array<string, string>|null> */
    private function companySteps(User $user): array
    {
        return [
            $this->welcome($user, 'Tell us here when a router, server or service has a problem. This guide takes about a minute.'),
            ['title' => 'Report a problem', 'text' => 'Press this, choose the problem and tell us what happened. Add photos or screenshots if you can.', 'target' => 'a[href$="/portal/tickets/create"]'],
            ['title' => 'Your company\'s tickets', 'text' => 'Everything your company has reported. "Needs your reply" means we are waiting for your answer.', 'target' => '.fi-ta'],
            ['title' => 'Talking to us', 'text' => 'Open a ticket to chat with us. You can send photos and files, and see when we have read your message.', 'picture' => 'company'],
            $user->isTelcoManager() ? ['title' => 'Your staff', 'text' => 'Add the people who may report problems. You get a temporary password to give them.', 'target' => $this->menu(PersonResource::getUrl('index', panel: 'portal'))] : null,
            ['title' => 'Notes from us', 'text' => 'Tips and instructions we have shared with your company.', 'target' => $this->menu(SharedNotes::getUrl(panel: 'portal'))],
            ...$this->lastSteps('When we reply, you will see it here.'),
        ];
    }

    /** @return array<string, string> */
    private function welcome(User $user, string $text): array
    {
        return ['title' => "Welcome, {$user->name}", 'text' => $text];
    }

    /** @return list<array<string, string>> */
    private function lastSteps(string $bell): array
    {
        return [
            ['title' => 'Alerts', 'text' => "{$bell} To get alerts on your phone too, open your menu and choose \"Alerts on this device\".", 'target' => '.fi-topbar-database-notifications-btn'],
            ['title' => 'That\'s it', 'text' => 'To see this guide again, open your menu and choose "How to use this app".', 'target' => '.fi-user-menu-trigger'],
        ];
    }

    private function menu(string $url): string
    {
        return ".fi-sidebar a[href=\"{$url}\"], .fi-topbar a[href=\"{$url}\"]";
    }
}

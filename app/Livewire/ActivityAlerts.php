<?php

namespace App\Livewire;

use App\Services\Push\WebPush;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/** Pop-ups while the site is open, and the switch for alerts when it isn't. */
class ActivityAlerts extends Component
{
    /** Kept in the session so moving between pages neither repeats nor misses one. */
    private const SEEN = 'activity.seen';

    /** Beyond this many at once, one pop-up says how many. */
    private const MOST = 3;

    public function mount(): void
    {
        $this->authorizeUser();
        auth()->user()->markSeen();

        if (! session()->has(self::SEEN)) {
            session([self::SEEN => ['at' => now()->toDateTimeString(), 'ids' => auth()->user()->notifications()->where('created_at', '>=', now()->startOfSecond())->pluck('id')->all()]]);
        }
    }

    /** @param string $path the page they are looking at, if any */
    #[Renderless]
    public function check(string $path = ''): void
    {
        $this->authorizeUser();

        if ($path !== '') {
            auth()->user()->markSeen();
        }

        $seen = session(self::SEEN, ['at' => now()->toDateTimeString(), 'ids' => []]);

        // Same-second arrivals are told apart by ID, since times are only stored to the second.
        $new = auth()->user()->unreadNotifications()->where('created_at', '>=', $seen['at'])->whereNotIn('id', $seen['ids'])->reorder('created_at')->get();

        if ($new->isEmpty()) {
            return;
        }

        $at = $new->last()->created_at->toDateTimeString();
        session([self::SEEN => ['at' => $at, 'ids' => [...($at === $seen['at'] ? $seen['ids'] : []), ...$new->filter(fn ($n) => $n->created_at->toDateTimeString() === $at)->pluck('id')->all()]]]);

        // No need to announce what is already on their screen.
        [$onScreen, $new] = $new->partition(fn ($n) => $path !== '' && parse_url($n->data['actions'][0]['url'] ?? '', PHP_URL_PATH) === $path);
        $onScreen->each->markAsRead();

        if ($new->count() > self::MOST) {
            Notification::make()->title("{$new->count()} new updates")->body('Open the bell to see them.')->icon('heroicon-o-bell')->duration(10000)->send();
        } else {
            $new->each(fn ($n) => Notification::fromDatabase($n)->duration(10000)->send());
        }

        // The bell catches up straight away.
        $this->dispatch('databaseNotificationsSent');
    }

    #[Renderless]
    public function subscribe(string $endpoint, WebPush $push): void
    {
        $this->authorizeUser();
        $push->subscribe(auth()->user(), $endpoint);
    }

    #[Renderless]
    public function unsubscribe(string $endpoint, WebPush $push): void
    {
        $this->authorizeUser();
        $push->unsubscribe(auth()->user(), $endpoint);
    }

    public function render(WebPush $push): View
    {
        return view('livewire.activity-alerts', ['key' => $push->publicKey(), 'channel' => 'App.Models.User.'.auth()->id(), 'staff' => auth()->user()->isStaff()]);
    }

    private function authorizeUser(): void
    {
        abort_unless(auth()->check(), 403);
    }
}

<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Filament\Admin\Resources\OnCallShiftResource;
use App\Models\OnCallShift;
use App\Models\User;
use App\Services\Pager\Pager;
use App\Services\Pager\PagerException;
use App\Services\Pager\Semaphore;
use App\Services\Support\OnCall;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Collection;

class PagerSettings extends SettingsPage
{
    protected static ?string $title = 'Alerts and paging';

    protected static ?string $slug = 'pager';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-device-phone-mobile';

    protected static ?int $navigationSort = 3;

    /** Everyone we may need to ring, now or on a coming shift. @return Collection<int, User> */
    public static function people(): Collection
    {
        $coming = OnCallShift::where('ends_at', '>', now())->with('user')->get()->pluck('user')->filter(fn (?User $user) => $user?->isStaff() && $user->is_active);

        return app(OnCall::class)->supervisors()->merge($coming)->unique('id')->sortBy('name')->values();
    }

    protected function fields(): array
    {
        $on = fn (Get $get): bool => (bool) $get('support.pager.enabled');
        $label = fn (?string $channel): string => ucfirst(Pager::CHANNELS[$channel] ?? 'choose how');

        return [
            Section::make('Urgent tickets')->description('When a company has an outage, your team is reached one way after another until someone presses "I\'m on it".')->columns(2)->schema([
                Toggle::make('support.pager.enabled')->label('Alert us about urgent tickets')->live()->columnSpanFull(),
                Toggle::make('support.pager.partial')->label('Also for partial outages (S2)')->visible($on)->columnSpanFull()
                    ->helperText('Turn this off if you only want phones rung for total outages (S1).'),
                Select::make('support.pager.librenms')->label('Automated LibreNMS alerts')->options(Pager::LIBRENMS_MODES)->required()->selectablePlaceholder(false)->visible($on)
                    ->helperText('Choose "Total outages (S1) only" to stop single-device Link Down alerts from ringing phones.'),
                Select::make('support.pager.audience')->label('Who to reach first')->options(Pager::AUDIENCES)->required()->selectablePlaceholder(false)->visible($on)
                    ->helperText('Supervisors are still brought in if nobody acknowledges in time.'),
                TextInput::make('support.pager.escalate_minutes')->label('Start on the supervisors too after')->integer()->minValue(1)->maxValue(60)->required()->suffix('minutes')->visible($on),
                TextInput::make('support.pager.give_up_hours')->label('Stop trying after')->integer()->minValue(1)->maxValue(24)->required()->suffix('hours')->visible($on)
                    ->helperText('Stops ringing automatically if nobody answers.'),
            ]),
            Section::make('Coverage right now')->visible($on)->columns(2)->schema([
                TextEntry::make('on_call_now')->label('On call now')->state(fn (): string => self::onCallSummary()),
                TextEntry::make('channel_readiness')->label('Channels ready')->state(fn (): string => self::channelSummary()),
            ]),
            Section::make('How we are reached, in order')->visible($on)
                ->description('Drag the steps to change the order. Each step waits after the one before, and stops as soon as someone is on it. A step that can\'t reach a person, like a text to someone without a mobile number, is skipped.')
                ->schema([
                    Repeater::make('support.pager.steps')->hiddenLabel()->required()->minItems(1)->maxItems(count(Pager::CHANNELS))
                        ->reorderable()->reorderableWithButtons()->addActionLabel('Add a step')->columns(2)
                        ->itemLabel(fn (array $state): string => $label($state['channel'] ?? null).(($state['wait'] ?? 0) > 0 ? ", {$state['wait']} min after the step before" : ', straight away'))
                        ->mutateDehydratedStateUsing(fn (?array $state): array => array_values($state ?? []))
                        ->schema([
                            Select::make('channel')->label('Reach them by')->required()->distinct()->live()
                                ->options(collect(Pager::CHANNELS)->map(fn (string $name, string $channel) => ucfirst($name).match ($channel) {
                                    'web' => ' (in the app and the browser)',
                                    'ntfy' => ', rings until swiped away',
                                    'sms' => ', through Semaphore',
                                    default => '',
                                })->all()),
                            TextInput::make('wait')->label('Wait first')->integer()->minValue(0)->maxValue(120)->required()->default(0)->suffix('minutes')->live(onBlur: true),
                        ]),
                ]),
            Section::make('Text messages')->visible($on)->collapsible()
                ->description('Sent through Semaphore to Philippine mobile numbers. Each alert uses the priority route, which skips the queue. Texts are kept to one part of 160 plain characters, so each costs 2 credits. Each person adds their own mobile number on their profile.')
                ->columns(2)->schema([
                    $this->secret('services.semaphore.key', 'Semaphore API key')->helperText('Find it at semaphore.co under Account.'),
                    TextInput::make('services.semaphore.sender')->label('Sender name')->maxLength(20)->regex('/^[A-Za-z0-9 ]*$/')
                        ->helperText('Only one Semaphore has approved. Leave empty for your account\'s default.'),
                ]),
            Section::make('Ring phones')->visible($on)->collapsible()->collapsed()->schema([
                TextInput::make('services.ntfy.url')->label('ntfy server')->required()->regex('#^https://[a-z0-9.-]+(:\d+)?$#i')
                    ->validationMessages(['regex' => 'Enter only the server\'s address, like https://ntfy.sh'])
                    ->helperText('The phone app uses ntfy. The free server allows 250 messages a day, and the company\'s name and the ticket\'s title pass through it. Change this only if you run your own.'),
            ]),
            Section::make('Who can be reached')->description('Each person sets up their phone and mobile number on their profile page. Telegram chat IDs are under People, and team Telegram groups are under Teams.')->visible($on)->schema([
                TextEntry::make('people')->hiddenLabel()->listWithLineBreaks()->bulleted()
                    ->state(fn () => self::people()->map(fn (User $user) => "{$user->name}: ".self::ways($user))->all()),
            ]),
        ];
    }

    private static function onCallSummary(): string
    {
        $scheduled = OnCallShift::now()->with('user')->get()->pluck('user')
            ->filter(fn (?User $user): bool => $user?->isStaff() && $user->is_active)
            ->unique('id')->pluck('name');

        if ($scheduled->isNotEmpty()) {
            return $scheduled->implode(', ');
        }

        $supervisors = app(OnCall::class)->supervisors()->pluck('name');

        return $supervisors->isEmpty()
            ? 'Nobody scheduled and no active supervisors'
            : 'No shift scheduled — falls back to supervisors ('.$supervisors->implode(', ').')';
    }

    private static function channelSummary(): string
    {
        return collect([
            'Web: ready',
            'ntfy: '.(filled(config('services.ntfy.url')) ? 'ready' : 'not set up'),
            'Telegram: '.(filled(config('services.telegram.bot_token')) ? (filled(config('services.telegram.group_chat_id')) ? 'ready (with team group)' : 'ready') : 'not set up'),
            'SMS: '.(Semaphore::enabled() ? 'ready' : 'not set up'),
            'Email: '.(EmailSettings::isReal(config('mail.default')) ? 'ready' : 'off'),
        ])->implode(' · ');
    }

    /** Which ways in the order can reach this person. */
    private static function ways(User $user): string
    {
        $ways = collect(Pager::steps())->pluck('channel')->reject(fn (string $channel) => $channel === 'web');
        $ready = $ways->filter(fn (string $channel) => Pager::canReach($user, $channel))->map(fn (string $channel) => Pager::CHANNELS[$channel]);
        $missing = $ways->reject(fn (string $channel) => Pager::canReach($user, $channel))->map(fn (string $channel) => Pager::CHANNELS[$channel]);

        return ($ready->isEmpty() ? 'only web notifications' : $ready->implode(', ')).($missing->isEmpty() ? '' : ' (not set up: '.$missing->implode(', ').')');
    }

    protected function tests(): array
    {
        return [
            Action::make('shifts')->label('On-call shifts')->color('gray')->url(fn () => OnCallShiftResource::getUrl())
                ->visible(fn () => Pager::enabled()),
            Action::make('mine')->label('Set up my phone')->color('gray')->url(fn () => Filament::getProfileUrl())
                ->visible(fn () => Pager::enabled()),
            Action::make('text')->label('Save and text me a test')->color('gray')->visible(fn () => Pager::enabled())
                ->action(function (Semaphore $semaphore): void {
                    $this->store();
                    $number = Semaphore::number(auth()->user()->phone);

                    if (! Semaphore::enabled() || ! $number) {
                        Notification::make()->warning()->title(Semaphore::enabled() ? 'Add your mobile number on your profile first' : 'Enter the Semaphore API key first')->send();

                        return;
                    }

                    try {
                        $semaphore->send($number, config('app.name').': text alerts work.');
                        $credits = rescue(fn () => $semaphore->credits(), report: false);
                        Notification::make()->success()->title('Sent. Check your phone.')->body($credits === null ? null : 'Credits left: '.number_format($credits))->send();
                    } catch (PagerException $e) {
                        Notification::make()->danger()->title('The test failed')->body($e->getMessage())->persistent()->send();
                    }
                }),
        ];
    }
}

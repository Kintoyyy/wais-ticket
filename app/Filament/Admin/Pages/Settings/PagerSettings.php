<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Models\OnCallShift;
use App\Models\User;
use App\Services\Pager\Pager;
use App\Services\Support\OnCall;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Collection;

class PagerSettings extends SettingsPage
{
    protected static ?string $title = 'Pager';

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

        return [
            Section::make('Ring our phones')->description('When a company has an outage, the on-call phone rings until someone is on it, even with the browser closed. It uses ntfy, a free app. The company\'s name and the ticket\'s title pass through it.')->schema([
                Toggle::make('support.pager.enabled')->label('Ring phones about urgent tickets')->live(),
                Toggle::make('support.pager.partial')->label('Also ring for partial outages (S2)')->visible($on)
                    ->helperText('This includes a critical LibreNMS alert about one device.'),
                TextInput::make('support.pager.escalate_minutes')->label('Ring the supervisors too after')->integer()->minValue(1)->maxValue(60)->required()->suffix('minutes')->visible($on),
                TextInput::make('services.ntfy.url')->label('ntfy server')->required()->regex('#^https://[a-z0-9.-]+(:\d+)?$#i')->visible($on)
                    ->validationMessages(['regex' => 'Enter only the server\'s address, like https://ntfy.sh'])
                    ->helperText('The free one allows 250 messages a day. Change this only if you run your own.'),
            ]),
            Section::make('Whose phones can ring')->description('Each person sets up their own phone on their profile page.')->visible($on)->schema([
                TextEntry::make('people')->hiddenLabel()->listWithLineBreaks()->bulleted()
                    ->state(fn () => self::people()->map(fn (User $user) => "{$user->name}: ".(filled($user->ntfy_topic) ? 'ready' : 'not set up yet'))->all()),
            ]),
        ];
    }

    protected function tests(): array
    {
        return [
            Action::make('mine')->label('Set up my phone')->color('gray')->url(fn () => Filament::getProfileUrl())
                ->visible(fn () => Pager::enabled()),
        ];
    }
}

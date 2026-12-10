<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Filament\Admin\Pages\Tunnels;
use App\Services\Cloudflare\CloudflareSync;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Illuminate\Support\HtmlString;

class CloudflareSettings extends SettingsPage
{
    protected static ?string $title = 'Cloudflare';

    protected static ?string $slug = 'cloudflare';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cloud';

    protected static ?int $navigationSort = 6;

    protected function fields(): array
    {
        return [
            Section::make('Domains and tunnels')
                ->description(new HtmlString('Lists every company\'s domains, subdomains and cloudflared tunnels on each company\'s Domains tab, updated each hour. Link each tunnel to its company under <strong>Tunnels</strong>. It only reads; nothing is changed in Cloudflare.<br><br>'
                    .'In Cloudflare, under My Profile, API Tokens, create a token with these permissions, all <strong>Read</strong>: <strong>Zone: Zone</strong>, <strong>Zone: DNS</strong>, and <strong>Account: Cloudflare Tunnel</strong>. Include all zones of your account.'))
                ->columns(2)->schema([
                    $this->secret('services.cloudflare.token', 'API token')->columnSpanFull(),
                    TextInput::make('services.cloudflare.account_id')->label('Account ID')->maxLength(64)->regex('/^[a-f0-9]{32}$/')
                        ->helperText('Only needed if the token can see more than one account. It is on the right of your account\'s home page in Cloudflare.'),
                ]),
        ];
    }

    protected function tests(): array
    {
        return [
            Action::make('test')->label('Save and sync now')->color('gray')->action(function (CloudflareSync $sync): void {
                $this->store();
                $result = $sync->run();

                if ($result['error']) {
                    Notification::make()->danger()->title('Could not sync')->body($result['error'])->persistent()->send();

                    return;
                }

                Notification::make()->success()->title("Found {$result['zones']} domains, {$result['hostnames']} subdomains and {$result['tunnels']} tunnels")
                    ->body(implode(' ', $result['warnings']) ?: null)
                    ->actions([Action::make('open')->label('Link tunnels to companies')->url(Tunnels::getUrl())])->persistent()->send();
            }),
        ];
    }
}

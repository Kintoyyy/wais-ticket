<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Notifications\Channels\TelegramChannel;
use App\Notifications\StaffAlert;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use RuntimeException;

class TelegramSettings extends SettingsPage
{
    protected static ?string $title = 'Telegram';

    protected static ?string $slug = 'telegram';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-paper-airplane';

    protected static ?int $navigationSort = 3;

    protected function fields(): array
    {
        return [
            Section::make('Telegram alerts')->description('Sends our team\'s alerts to Telegram. Message @BotFather there to make a bot, then paste its token here. Each person also needs their chat ID, under People.')->schema([
                $this->secret('services.telegram.bot_token', 'Bot token')->regex('/^\d+:[\w-]+$/')->validationMessages(['regex' => 'That is not a bot token. It looks like 123456:ABC-def.']),
            ]),
        ];
    }

    protected function tests(): array
    {
        return [
            Action::make('test')->label('Save and send me a test')->color('gray')->action(function (): void {
                $this->store();
                $user = auth()->user();

                if (blank(config('services.telegram.bot_token')) || blank($user->telegram_chat_id)) {
                    Notification::make()->warning()->title(blank(config('services.telegram.bot_token')) ? 'Enter the bot token first' : 'Add your own chat ID under People first')->send();

                    return;
                }

                try {
                    app(TelegramChannel::class)->send($user, new StaffAlert('Test from '.config('app.name'), 'If you can read this, Telegram alerts work.'));
                    Notification::make()->success()->title('Sent. Check Telegram.')->send();
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('The test failed')->body($e->getMessage())->persistent()->send();
                }
            }),
        ];
    }
}

<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Notifications\Channels\TelegramChannel;
use App\Notifications\StaffAlert;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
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
                TextInput::make('services.telegram.group_chat_id')->label('Team / NOC group chat ID')->maxLength(64)->regex('/^-?\d+$/')
                    ->placeholder('-1001234567890')
                    ->validationMessages(['regex' => 'Enter a numeric chat ID, like -1001234567890.'])
                    ->helperText('Optional. Urgent tickets and acknowledgements are posted once to this group so everyone sees them. Each team can also set its own group under Settings → Tickets → Teams.'),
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
            Action::make('testGroup')->label('Save and test the group')->color('gray')->action(function (): void {
                $this->store();
                $chatId = (string) config('services.telegram.group_chat_id');

                if (blank(config('services.telegram.bot_token')) || $chatId === '') {
                    Notification::make()->warning()->title(blank(config('services.telegram.bot_token')) ? 'Enter the bot token first' : 'Enter the team group chat ID first')->send();

                    return;
                }

                try {
                    app(TelegramChannel::class)->sendToChat($chatId, 'Test from '.config('app.name').': team group alerts work.');
                    Notification::make()->success()->title('Sent. Check the Telegram group.')->send();
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('The test failed')->body($e->getMessage())->persistent()->send();
                }
            }),
        ];
    }
}

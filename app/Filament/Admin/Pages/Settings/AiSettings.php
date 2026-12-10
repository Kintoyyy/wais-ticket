<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Services\Ai\AiException;
use App\Services\Ai\Assistant;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

class AiSettings extends SettingsPage
{
    protected static ?string $title = 'AI';

    protected static ?string $slug = 'ai';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-sparkles';

    protected static ?int $navigationSort = 4;

    protected function fields(): array
    {
        $on = fn (Get $get): bool => (bool) $get('services.ai.enabled');
        $services = [Assistant::OPENROUTER => 'OpenRouter', Assistant::GEMINI => 'Google Gemini'];
        $current = config('services.ai.base_url');

        return [
            Section::make('AI help')->description('Sums up tickets, checks devices and improves wording. It sends what people write and device details to the service you choose, which may charge for each use. On Gemini\'s free plan, Google may also use it to train its AI.')->columns(2)->schema([
                Toggle::make('services.ai.enabled')->label('Use AI help')->live()->columnSpanFull(),
                Select::make('services.ai.base_url')->label('Service')->options($services + [$current => $current])->required()->selectablePlaceholder(false)->live()->visible($on)
                    ->afterStateUpdated(fn (Set $set, string $state) => $set('services.ai.model', Assistant::MODELS[$state][0] ?? null)),
                TextInput::make('services.ai.model')->label('Model')->required()->maxLength(120)->regex('#^[\w./:~-]+$#')->visible($on)
                    ->datalist(fn (Get $get) => Assistant::MODELS[$get('services.ai.base_url')] ?? []),
                // One service must never be sent another's key.
                $this->secret('services.ai.key', 'API key')->visible($on)->columnSpanFull()
                    ->required(fn (Get $get) => blank(config('services.ai.key')) || $get('services.ai.base_url') !== config('services.ai.base_url'))
                    ->helperText(fn (Get $get) => $get('services.ai.base_url') === Assistant::GEMINI ? 'Get one at aistudio.google.com/apikey.' : 'Get one at openrouter.ai/keys.'),
                Toggle::make('services.ai.companies')->label('Companies can use "Improve with AI" too')->columnSpanFull()->visible($on),
                Textarea::make('services.ai.instructions')->label('Extra instructions')->rows(4)->maxLength(3000)->columnSpanFull()->visible($on)
                    ->placeholder('Such as: Write summaries in Filipino. Routers at Site A are being replaced, so ignore their old alerts.')
                    ->helperText('Sent with every request, so leave out passwords.')
                    ->aiGuide('Instructions for an AI that sums up tickets and checks devices for our support team. One short instruction per line, written as a command.'),
            ]),
            Section::make('Morning briefing')->description('Each working day, those of our team who turn it on (on the Morning briefing page) get their tickets, how the networks are and what changed, with a summary and to-do list written by the AI. Without AI help it still lists the facts.')->schema([
                TextInput::make('support.briefing.at')->label('Send it at')->type('time')->required()->rule('date_format:H:i')
                    ->helperText('Only on the working days set in Ticket Rules, and never on Holidays.'),
            ]),
            Section::make('Daily device check')->visible($on)->columns(2)->schema([
                Toggle::make('services.ai.daily_check')->label('Check every company\'s devices each day')->live()->columnSpanFull(),
                TextInput::make('services.ai.check_at')->label('At')->type('time')->required()->rule('date_format:H:i')->visible(fn (Get $get) => (bool) $get('services.ai.daily_check')),
            ]),
        ];
    }

    protected function tests(): array
    {
        return [
            Action::make('test')->label('Save and test the key')->color('gray')->action(function (Assistant $assistant): void {
                $this->store();

                if (! Assistant::enabled()) {
                    Notification::make()->warning()->title('AI help is off')->send();

                    return;
                }

                try {
                    $assistant->test();
                    Notification::make()->success()->title('The key works')->send();
                } catch (AiException $e) {
                    Notification::make()->danger()->title('The test failed')->body($e->getMessage())->persistent()->send();
                }
            }),
        ];
    }
}

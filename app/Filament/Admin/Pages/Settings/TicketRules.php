<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Filament\Admin\Resources\SlaTargetResource;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;

class TicketRules extends SettingsPage
{
    protected static ?string $slug = 'ticket-rules';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-scale';

    protected static string|\UnitEnum|null $navigationGroup = 'Tickets';

    protected static ?int $navigationSort = 1;

    protected function fields(): array
    {
        $number = fn (string $key, string $label, int $min, int $max, string $unit) => TextInput::make($key)->label($label)->integer()->minValue($min)->maxValue($max)->required()->suffix($unit);

        return [
            Section::make('New and finished tickets')->columns(2)->schema([
                Toggle::make('support.tickets.auto_assign')->label('Assign new tickets automatically')->columnSpanFull()
                    ->helperText('Issue types decide who gets each kind. When this is off, supervisors are told instead.'),
                $number('support.tickets.auto_close_days', 'Close a resolved ticket after', 0, 90, 'days')->helperText('0 means never.'),
                $number('support.tickets.reopen_days', 'A reply reopens a closed ticket for', 0, 90, 'days')->helperText('After that, it starts a new ticket.'),
            ]),
            Section::make('Late tickets')->columns(3)->schema([
                $number('support.late.warn_percent', 'Warn us at', 10, 99, '%')->helperText('Of the time allowed.'),
                $number('support.late.repeat_minutes', 'Remind us every', 5, 240, 'minutes')->helperText('While an urgent ticket has no reply.'),
                $number('support.late.repeats', 'Stop after', 0, 20, 'reminders'),
            ]),
            Section::make('Working hours')->description('For response targets that count working hours only. Holidays are skipped too.')->columns(2)->schema([
                CheckboxList::make('support.business.days')->label('Days')->required()->columns(['default' => 2, 'sm' => 4, 'xl' => 7])->columnSpanFull()
                    ->options([1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'])
                    ->dehydrateStateUsing(fn (array $state) => collect($state)->map(fn ($day) => (int) $day)->sort()->values()->all()),
                TextInput::make('support.business.start')->label('From')->type('time')->required()->rule('date_format:H:i'),
                TextInput::make('support.business.end')->label('Until')->type('time')->required()->rule('date_format:H:i')->after('support.business.start')
                    ->validationMessages(['after' => 'This must be later than the start.']),
            ]),
        ];
    }

    protected function store(): void
    {
        $before = config('support.business');
        parent::store();

        if (config('support.business') !== $before) {
            SlaTargetResource::refreshOpenTickets();
        }
    }
}

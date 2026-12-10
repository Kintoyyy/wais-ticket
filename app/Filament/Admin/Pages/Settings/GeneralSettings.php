<?php

namespace App\Filament\Admin\Pages\Settings;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;

class GeneralSettings extends SettingsPage
{
    protected static ?string $title = 'General';

    protected static ?string $slug = 'general';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?int $navigationSort = 1;

    protected function fields(): array
    {
        $zones = timezone_identifiers_list();

        return [
            Section::make('This app')->columns(2)->schema([
                TextInput::make('app.name')->label('Name')->required()->maxLength(60)->helperText('Shown at the top of every page, in emails and on reports.'),
                Select::make('app.display_timezone')->label('Timezone')->options(array_combine($zones, $zones))->searchable()->required(),
            ]),
            Section::make('Reports and payments')->schema([
                Toggle::make('support.monthly_reports')->label('Draft a report for every company on the 1st of the month'),
                Toggle::make('support.payment_reminders')->label('Remind admins about unpaid bills'),
                Toggle::make('support.billing.company_emails')->label('Email companies their bills, with the PDF')->live()
                    ->helperText('They go to the company\'s managers and its billing email. Late bills are sent again each week.'),
                TextInput::make('support.billing.days_before')->label('Send each bill this long before it is due')->integer()->minValue(0)->maxValue(60)->suffix('days')
                    ->required()->visible(fn (Get $get) => (bool) $get('support.billing.company_emails')),
                Textarea::make('support.billing.payment_details')->label('How to pay the business')->rows(3)->maxLength(1000)
                    ->placeholder("BDO Savings 0012 3456 7890, Wais IT Services\nGCash 0917 123 4567, Kent R.")
                    ->helperText('Printed on bills paid to the business. Each of our team adds their own on their profile, for bills paid to them.'),
            ]),
        ];
    }

    public function save(): void
    {
        parent::save();
        // So the name at the top changes too.
        $this->redirect(static::getUrl());
    }
}

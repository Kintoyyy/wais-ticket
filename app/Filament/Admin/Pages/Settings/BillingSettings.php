<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Filament\Support\WaysToPay;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;

/** Bills for companies, and how they pay the business. Each company can change some of it on its own page. */
class BillingSettings extends SettingsPage
{
    protected static ?string $title = 'Billing';

    protected static ?string $slug = 'billing';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?int $navigationSort = 2;

    protected function fields(): array
    {
        return [
            Section::make('Bills by email')->description('Each company can turn these off, or choose its own number of days, under Edit on its page.')->schema([
                Toggle::make('support.billing.company_emails')->label('Email companies their bills, with the PDF')->live()
                    ->helperText('Only companies we show billing to. Bills go to their managers and billing email, and late ones again each week.'),
                TextInput::make('support.billing.days_before')->label('Send each bill this long before it is due')->integer()->minValue(0)->maxValue(60)->suffix('days')
                    ->required()->visible(fn (Get $get) => (bool) $get('support.billing.company_emails')),
            ]),
            Section::make('How to pay the business')->description('For bills paid to the business. Each of our team adds their own on their profile, for bills paid to them.')->schema([
                WaysToPay::field('support.billing.ways_to_pay'),
                Textarea::make('support.billing.payment_details')->label('Anything else they should know')->rows(3)->maxLength(1000)
                    ->placeholder('Write the bill number as the reference. Send the receipt from the portal under Billing.'),
            ]),
        ];
    }
}

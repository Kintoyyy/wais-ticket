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
            Section::make('On bills and receipts')->description('Printed at the top of every bill and receipt paid to the business, under its name, '.config('app.name').'.')->columns(2)->schema([
                Textarea::make('support.billing.business_address')->label('Business address')->rows(3)->maxLength(500)->columnSpanFull(),
                TextInput::make('support.billing.business_tin')->label('TIN')->maxLength(30)->placeholder('000-000-000-00000'),
                TextInput::make('support.billing.receipt_title')->label('Receipts are called')->required()->maxLength(40)
                    ->datalist(['Acknowledgement Receipt', 'Official Receipt', 'Payment Receipt'])
                    ->helperText('Use "Official Receipt" only if your receipts are registered with the BIR.'),
            ]),
            Section::make('Bills by email')->description('Each company can turn these off, or choose its own number of days, under Edit on its page.')->schema([
                Toggle::make('support.billing.company_emails')->label('Email companies their bills, with the PDF')->live()
                    ->helperText('Only companies we show billing to. Bills go to their managers and billing email, and late ones again each week.'),
                TextInput::make('support.billing.days_before')->label('Send each bill this long before it is due')->integer()->minValue(0)->maxValue(60)->suffix('days')
                    ->required()->visible(fn (Get $get) => (bool) $get('support.billing.company_emails')),
                Toggle::make('support.billing.email_receipts')->label('Email a receipt when we record a payment')
                    ->helperText('To the same people as bills. You can untick it for one payment when you record it.'),
            ]),
            Section::make('How to pay the business')->description('For bills paid to the business. Each of our team adds their own on their profile, for bills paid to them.')->schema([
                WaysToPay::field('support.billing.ways_to_pay'),
                Textarea::make('support.billing.payment_details')->label('Anything else they should know')->rows(3)->maxLength(1000)
                    ->placeholder('Write the bill number as the reference. Send the receipt from the portal under Billing.'),
            ]),
        ];
    }
}

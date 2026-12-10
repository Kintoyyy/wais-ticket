<?php

namespace App\Filament\Support;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;

/** Where a company can send money: GCash, a bank account and so on, each with its QR code if there is one. */
class WaysToPay
{
    public const DISK = 'public';

    public const DIR = 'payment-qr';

    public static function field(string $name): Repeater
    {
        return Repeater::make($name)->label('Ways to pay')->defaultItems(0)->maxItems(6)->columns(2)->collapsible()
            ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)->addActionLabel('Add a way to pay')
            ->schema([
                TextInput::make('name')->label('Bank or wallet')->required()->maxLength(60)->placeholder('GCash')
                    ->datalist(['GCash', 'Maya', 'BPI', 'BDO', 'Metrobank', 'UnionBank', 'Security Bank', 'Landbank', 'Cash']),
                TextInput::make('account')->label('Account name and number')->maxLength(200)->placeholder('Juan Dela Cruz, 0917 123 4567'),
                FileUpload::make('qr')->label('QR code')->image()->disk(self::DISK)->directory(self::DIR)->visibility('public')
                    // No SVG: it can carry scripts.
                    ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])->maxSize(2048)
                    ->automaticallyResizeImagesMode('contain')->automaticallyResizeImagesToWidth('800')->automaticallyResizeImagesToHeight('800')->imageResizeUpscale(false)
                    ->helperText('Optional. A screenshot of the GCash or bank QR code. It goes on the bill and their Billing page.')->columnSpanFull(),
            ]);
    }
}

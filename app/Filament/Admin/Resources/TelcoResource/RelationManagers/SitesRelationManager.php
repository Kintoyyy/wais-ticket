<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Models\Site;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Where the company's servers and routers are, for the map on its page. */
class SitesRelationManager extends RelationManager
{
    protected static string $relationship = 'sites';

    protected static ?string $title = 'Locations';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-map-pin';

    public function isReadOnly(): bool
    {
        return false;
    }

    /**
     * Coordinates from a Google Maps or OpenStreetMap link, or typed as "15.1450, 120.5887".
     *
     * @return array{float, float}|null
     */
    public static function coordinates(?string $text): ?array
    {
        $patterns = ['/@(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/', '/!3d(-?\d+(?:\.\d+)?)!4d(-?\d+(?:\.\d+)?)/', '/[?&](?:q|query|ll|mlat)=(-?\d+(?:\.\d+)?)(?:,|%2C|&mlon=)\s*(-?\d+(?:\.\d+)?)/i', '/#map=\d+\/(-?\d+(?:\.\d+)?)\/(-?\d+(?:\.\d+)?)/', '/^\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*$/'];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, (string) $text, $match) && abs((float) $match[1]) <= 90 && abs((float) $match[2]) <= 180) {
                return [(float) $match[1], (float) $match[2]];
            }
        }

        return null;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(255)->placeholder('Bamban POP')
                ->disabled(fn (?Site $record) => $record?->librenms_location_id !== null)
                ->helperText(fn (?Site $record) => $record?->librenms_location_id !== null ? 'From LibreNMS. Rename it there.' : null),
            TextInput::make('paste')->label('Paste a map link or coordinates')->dehydrated(false)->live(onBlur: true)
                ->placeholder('https://maps.app.goo.gl/… or 15.1450, 120.5887')
                ->helperText('From Google Maps: right-click the place and click the numbers to copy them, or copy the link from the address bar.')
                ->afterStateUpdated(function (?string $state, Set $set): void {
                    if ($point = self::coordinates($state)) {
                        $set('lat', $point[0]);
                        $set('lng', $point[1]);
                    }
                }),
            TextInput::make('lat')->label('Latitude')->numeric()->minValue(-90)->maxValue(90)->requiredWith('lng'),
            TextInput::make('lng')->label('Longitude')->numeric()->minValue(-180)->maxValue(180)->requiredWith('lat'),
            Textarea::make('notes')->rows(2)->columnSpanFull()->placeholder('How to get in, who has the key, rack number.')->maxLength(2000),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('location')
            ->defaultSort('name')
            ->modifyQueryUsing(fn ($query) => $query->withCount(['assets' => fn ($q) => $q->whereNull('archived_at')]))
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (Site $record) => $record->librenms_location_id ? 'From LibreNMS' : null),
                TextColumn::make('assets_count')->label('Devices'),
                TextColumn::make('where')->label('On the map')->placeholder('Not yet: add its coordinates')
                    ->state(fn (Site $record) => $record->lat !== null && $record->lng !== null ? round((float) $record->lat, 5).', '.round((float) $record->lng, 5) : null)
                    ->url(fn (Site $record) => $record->lat !== null ? "https://www.openstreetmap.org/?mlat={$record->lat}&mlon={$record->lng}#map=17/{$record->lat}/{$record->lng}" : null, shouldOpenInNewTab: true),
                TextColumn::make('notes')->limit(60)->wrap()->toggleable(),
            ])
            ->headerActions([CreateAction::make()->label('Add a location')])
            ->recordActions([
                EditAction::make(),
                // LibreNMS would only add it back.
                DeleteAction::make()->visible(fn (Site $record) => $record->librenms_location_id === null)
                    ->modalDescription('Its devices stay, without a location.'),
            ]);
    }
}

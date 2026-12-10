<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Filament\Support\Improve;
use App\Models\TelcoContract;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ContractsRelationManager extends RelationManager
{
    protected static string $relationship = 'contracts';

    protected static ?string $title = 'Contract';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-document-text';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            // New contracts start from our usual terms, which are only the server side. Change anything that differs.
            TextInput::make('title')->hintActions(Improve::actions())->required()->maxLength(255)->default('Managed Server Support')
                ->aiGuide('A short name for the support contract, in title case. No company name, since the contract is already on its page.'),
            TextInput::make('support_hours')->maxLength(255)->default('24/7 for outages (S1 and S2). Mon to Sat, 8 AM to 6 PM for the rest.'),
            Textarea::make('in_scope')->label('What we support')->rows(4)->default(implode("\n", [
                '- MikroTik routers: routing, BGP and OSPF',
                '- PPPoE, DHCP and the RADIUS server',
                '- Firewall, NAT and bandwidth queues',
                '- Virtual machines and containers on Proxmox',
                '- DNS, monitoring (LibreNMS) and other services we set up',
                '- Backups of router settings and servers',
            ]))
                ->aiGuide('The equipment, systems and services this contract covers. A list with one item per line, each starting with "- ". Keep each item short. Split a sentence that lists several things into one item each.'),
            Textarea::make('out_of_scope')->label('What we do not support')->rows(4)->default(implode("\n", [
                '- Fiber cuts, splicing and other physical repairs',
                '- OLTs, ONUs and subscriber equipment on site',
                '- Power, cooling and hardware replacement',
                '- Upstream provider outages (we report them for you)',
                '- Billing and subscriber accounts',
            ]))
                ->aiGuide('The problems, equipment and work this contract does not cover. A list with one item per line, each starting with "- ". Keep each item short. Split a sentence that lists several things into one item each.'),
            DatePicker::make('starts_on')->default(fn () => today()),
            DatePicker::make('ends_on')->afterOrEqual('starts_on')->default(fn () => today()->addYear()->subDay()),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('contract')
            ->columns([
                TextColumn::make('title'),
                TextColumn::make('in_scope')->label('We support')->wrap()->limit(150),
                TextColumn::make('out_of_scope')->label('Not supported')->wrap()->limit(150),
                TextColumn::make('support_hours'),
                TextColumn::make('ends_on')->date()->color(fn (TelcoContract $record) => $record->ends_on?->lte(now()->addDays(30)) ? 'danger' : null),
            ])
            ->headerActions([CreateAction::make()])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }
}

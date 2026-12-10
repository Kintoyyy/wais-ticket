<?php

use App\Enums\Role;
use App\Filament\Admin\Resources\TelcoResource\Pages\ViewTelco;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\ContractsRelationManager;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\SitesRelationManager;
use App\Models\Asset;
use App\Models\Site;
use App\Models\Telco;
use App\Models\User;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['app.require_staff_mfa' => false]);
    Filament::setCurrentPanel('admin');
    $this->actingAs(User::factory()->role(Role::Admin)->create());
    $this->telco = Telco::factory()->create();
    $this->tab = fn (string $manager) => livewire($manager, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class]);
});

it('reads coordinates from map links and typed numbers', function (string $text, ?array $point) {
    expect(SitesRelationManager::coordinates($text))->toBe($point);
})->with([
    ['https://www.google.com/maps/place/Bamban/@15.2745,120.5644,15z', [15.2745, 120.5644]],
    ['https://www.google.com/maps/place/x/data=!3m1!4b1!4m6!3m5!1s0x0!8m2!3d15.1450!4d120.5887', [15.145, 120.5887]],
    ['https://www.openstreetmap.org/?mlat=15.1450&mlon=120.5887#map=17/15.1450/120.5887', [15.145, 120.5887]],
    ['15.1450, 120.5887', [15.145, 120.5887]],
    ['95, 120', null],
    ['Bamban, Tarlac', null],
]);

it('adds a location from a pasted link and shows it on the map', function () {
    ($this->tab)(SitesRelationManager::class)->mountTableAction('create')
        ->setTableActionData(['name' => 'Bamban POP', 'paste' => '15.1450, 120.5887'])
        ->assertTableActionDataSet(['lat' => 15.145, 'lng' => 120.5887])
        ->callMountedTableAction()->assertHasNoTableActionErrors();

    $site = Site::sole();
    Asset::create(['telco_id' => $this->telco->id, 'site_id' => $site->id, 'name' => 'core-ccr', 'is_up' => false]);

    livewire(ViewTelco::class, ['record' => $this->telco->id])
        ->assertSee(['Server locations', 'server-map.js', 'Bamban POP', 'core-ccr'], false);
});

it('leaves the map out until a place has coordinates', function () {
    Site::create(['telco_id' => $this->telco->id, 'name' => 'Somewhere']);

    livewire(ViewTelco::class, ['record' => $this->telco->id])->assertDontSee('Server locations');
});

it('shows whom to call at each upstream provider', function () {
    $this->telco->update(['upstreams' => [[
        'name' => 'Infinivan', 'hotline' => '(02) 8123 4567', 'noc_email' => 'noc@infinivan.test',
        'account_manager' => 'Ria Santos', 'account_manager_phone' => '0917 555 0101', 'notes' => 'Call Ria for planned work.',
    ]]]);

    livewire(ViewTelco::class, ['record' => $this->telco->id])
        ->assertSee(['Infinivan', 'Ria Santos', 'tel:0917', 'mailto:noc@infinivan.test', 'Call Ria for planned work.'], false);
});

it('starts a new contract from our usual server-side terms', function () {
    ($this->tab)(ContractsRelationManager::class)->mountTableAction('create')
        ->assertTableActionDataSet(fn (array $data) => str_contains($data['in_scope'], 'MikroTik') && str_contains($data['out_of_scope'], 'Fiber')
            && $data['starts_on'] === today()->toDateString());
});

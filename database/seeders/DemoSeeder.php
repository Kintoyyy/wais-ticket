<?php

namespace Database\Seeders;

use App\Enums\NoteCategory;
use App\Enums\Role;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Enums\TransactionType;
use App\Models\IssueType;
use App\Models\LibrenmsConnection;
use App\Models\MonitorAlert;
use App\Models\Team;
use App\Models\Telco;
use App\Models\User;
use App\Services\Billing\Ledger;
use App\Services\Tickets\TicketService;
use Illuminate\Database\Seeder;

/** Made-up companies and people for trying things out. Every password is "password", so local only. */
class DemoSeeder extends Seeder
{
    public function run(TicketService $tickets, Ledger $ledger): void
    {
        if (! app()->environment('local', 'testing')) {
            $this->command?->error('Demo data is only for local use.');

            return;
        }

        $person = function (string $name, string $email, Role $role, ?Telco $telco = null): User {
            return User::factory()->create(['name' => $name, 'email' => $email, 'role' => $role, 'telco_id' => $telco?->id]);
        };

        $admin = $person('Demo Admin', 'admin@wais.test', Role::Admin);
        $net = $person('Demo Network Agent', 'network@wais.test', Role::Agent);
        $net2 = $person('Demo Network Agent 2', 'network2@wais.test', Role::Agent);
        $srv = $person('Demo Server Agent', 'server@wais.test', Role::Agent);
        Team::firstWhere('name', 'MikroTik and network')->users()->sync([$net->id, $net2->id]);
        Team::firstWhere('name', 'Servers and services')->users()->sync([$srv->id]);

        $issue = fn (string $slug) => IssueType::firstWhere('slug', $slug)->id;

        foreach ([['Islanet Demo Telecom', 'ISLANET', 'islanet'], ['Bayline Demo Broadband', 'BAYLINE', 'bayline']] as $n => [$name, $code, $slug]) {
            $telco = Telco::create(['name' => $name, 'code' => $code, 'asn' => 'AS6450'.$n, 'technology' => 'FTTH and wireless',
                'subscriber_count' => 12000 * ($n + 1), 'account_manager_id' => $admin->id, 'upstreams' => [['name' => 'Example Upstream', 'hotline' => '555-0100']]]);
            $manager = $person("{$code} Manager", "manager@{$slug}.test", Role::TelcoManager, $telco);
            $staff = $person("{$code} Staff", "staff@{$slug}.test", Role::TelcoUser, $telco);

            $telco->contacts()->createMany([
                ['name' => 'NOC desk', 'position' => 'First contact', 'escalation_level' => 1, 'phone' => '555-0101', 'preferred_channel' => 'Viber', 'available_hours' => '24/7'],
                ['name' => "{$code} Manager", 'position' => 'Network manager', 'escalation_level' => 2, 'phone' => '555-0102', 'instructions' => 'Call only for S1'],
            ]);
            $telco->contracts()->create(['title' => 'Managed services', 'in_scope' => 'MikroTik routers, VMs, services', 'out_of_scope' => 'Fiber, power, on-site work',
                'support_hours' => '24/7 for S1 and S2', 'starts_on' => now()->startOfYear(), 'ends_on' => now()->addMonths(3)]);
            $telco->notes()->createMany([
                ['title' => 'Ask the NOC before rebooting the core router', 'body' => 'It carries the billing VPN too. Call the NOC desk first.', 'category' => NoteCategory::Quirk, 'is_pinned' => true, 'owner_id' => $admin->id],
                ['title' => 'How to take a useful screenshot', 'body' => 'Show the whole window, including the time and the router name.', 'category' => NoteCategory::Procedure, 'is_shared' => true, 'owner_id' => $admin->id],
            ]);

            // Only the first company pays a retainer.
            if ($n === 0) {
                $ledger->saveRetainer($telco, ['amount' => 50000, 'cycle' => 'monthly', 'due_day' => 5, 'starts_on' => Ledger::today()->startOfMonth()->subMonths(2)->toDateString(), 'included_hours' => 20], $admin);
                $ledger->record($telco, TransactionType::Payment, ['amount' => 100000, 'occurred_on' => Ledger::today()->subDays(20)->toDateString(), 'method' => 'bank', 'reference' => 'DEMO-1001'], $admin);
            }

            // Switched off, so the demo never contacts a real server.
            $nms = LibrenmsConnection::create(['telco_id' => $telco->id, 'base_url' => 'https://librenms.example', 'api_token' => 'demo', 'is_enabled' => false]);
            $site = $telco->sites()->create(['name' => 'Main data room']);
            $core = $telco->assets()->create(['librenms_connection_id' => $nms->id, 'librenms_device_id' => 1, 'site_id' => $site->id, 'name' => 'core-router', 'ip' => '192.0.2.1', 'os' => 'routeros', 'hardware' => 'CCR2116', 'is_up' => true]);
            $vm = $telco->assets()->create(['librenms_connection_id' => $nms->id, 'librenms_device_id' => 2, 'site_id' => $site->id, 'parent_id' => $core->id, 'name' => 'radius-vm', 'ip' => '192.0.2.10', 'os' => 'linux', 'is_up' => true]);
            $telco->assets()->create(['librenms_connection_id' => $nms->id, 'librenms_device_id' => 3, 'site_id' => $site->id, 'name' => 'olt-1', 'ip' => '192.0.2.20', 'os' => 'huawei-olt', 'is_up' => true]);
            MonitorAlert::create(['telco_id' => $telco->id, 'librenms_connection_id' => $nms->id, 'asset_id' => $vm->id, 'external_id' => 1, 'device_id' => 2, 'rule_id' => 1,
                'rule_name' => 'Disk almost full', 'severity' => 'warning', 'open_key' => "{$nms->id}:1", 'raised_at' => now()->subMinutes(40), 'last_seen_at' => now()]);

            $one = $tickets->create(['issue_type_id' => $issue('mikrotik'), 'subject' => 'PPPoE users cannot connect', 'description' => "About 200 users dropped at 9 AM.\nRestarting their modems does not help.",
                'severity' => 's2', 'asset_id' => $core->id, 'answers' => ['router' => 'core-router', 'changed' => 'Not sure']], TicketSource::Portal, $staff);
            $agent = $one->assignee;
            $tickets->reply($one, $agent, 'RADIUS timeouts in the log. Checking the VM before touching the router.', true, TicketSource::Staff);
            $tickets->reply($one, $agent, "Hi, we're seeing the same drop and are checking it now.", false, TicketSource::Staff);

            $two = $tickets->create(['telco_id' => $telco->id, 'issue_type_id' => $issue('service'), 'contact_name' => 'NOC desk', 'subject' => 'Billing page shows error 500', 'description' => 'Reported by chat. Started after lunch.',
                'answers' => ['service' => 'Billing system']], TicketSource::Viber, $admin);
            $tickets->reply($two, $srv, 'Hi, could you send a screenshot of the error?', false, TicketSource::Staff);
            $tickets->changeStatus($two, TicketStatus::WaitingTelco, $srv);

            $tickets->create(['issue_type_id' => $issue('request'), 'subject' => 'New VPN user for our accountant', 'description' => 'Please add one VPN account.', 'severity' => 's4'], TicketSource::Portal, $manager);
        }
    }
}

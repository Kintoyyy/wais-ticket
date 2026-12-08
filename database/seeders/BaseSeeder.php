<?php

namespace Database\Seeders;

use App\Models\CannedReply;
use App\Models\IssueType;
use App\Models\SlaTarget;
use App\Models\Team;
use Illuminate\Database\Seeder;

/** Starting teams, issues and replies for a real installation. All editable in Settings. */
class BaseSeeder extends Seeder
{
    public function run(): void
    {
        $network = Team::firstOrCreate(['name' => 'MikroTik and network'])->id;
        $servers = Team::firstOrCreate(['name' => 'Servers and services'])->id;
        $q = fn (string $key, string $label, string $type = 'text', bool $required = false, array $options = [], bool $device = false) => compact('key', 'label', 'type', 'required', 'options', 'device');

        $types = [
            ['mikrotik', 'MikroTik router', 'Router down, PPPoE, hotspot, VPN, firewall or routing', $network, 's2',
                [$q('router', 'Which router? (name or IP)', required: true, device: true), $q('changed', 'Did anyone change its settings recently?', 'select', options: ['No', 'Yes', 'Not sure'])]],
            ['vm-server', 'Server or VM', 'A server or virtual machine is down, full or not responding', $servers, 's2',
                [$q('server', 'Which server or VM? (name or IP)', required: true, device: true), $q('error', 'Any error message?', 'long')]],
            ['service', 'Service or application', 'RADIUS, DNS, DHCP, billing system, monitoring', $servers, 's3',
                [$q('service', 'Which service?', 'select', true, ['RADIUS', 'DNS', 'DHCP', 'Billing system', 'LibreNMS', 'Other']), $q('error', 'Any error message?', 'long')]],
            ['slow', 'Slow or unstable internet', 'Slow speed, lag or packet loss for many customers', $network, 's3',
                [$q('speed', 'Speed test result (and attach a screenshot)'), $q('area', 'Which area or customers?', required: true), $q('when', 'When is it worst?')]],
            ['access', 'Login or account', 'Cannot sign in, or needs a new account', $servers, 's3',
                [$q('system', 'Which system?', required: true), $q('username', 'Username (never send the password)')]],
            ['request', 'Change or new setup', 'Something new, or a change to how things work now', $network, 's4',
                [$q('needed_by', 'When do you need it?')]],
            ['physical', 'Fiber cut or physical problem', 'Fiber, cables, power, ONU or on-site equipment', null, 's3', []],
        ];

        foreach ($types as $i => [$slug, $name, $description, $team, $severity, $questions]) {
            IssueType::firstOrCreate(['slug' => $slug], [
                'name' => $name, 'description' => $description, 'team_id' => $team, 'default_severity' => $severity,
                'questions' => $questions, 'sort' => $i, 'in_scope' => $slug !== 'physical',
                'out_of_scope_message' => $slug === 'physical'
                    ? "Please contact your own field team for fiber, cable, power and on-site problems.\nWe look after MikroTik routers, servers, VMs and services. If the line is fine but the router or service isn't, choose that instead."
                    : null,
            ]);
        }

        // Starting points. Replace them with what your contracts say, under Settings.
        foreach ([['s1', 15, 240, false], ['s2', 30, 480, false], ['s3', 240, 1080, true], ['s4', 540, 2700, true]] as [$severity, $response, $resolve, $businessHours]) {
            SlaTarget::firstOrCreate(['telco_id' => null, 'severity' => $severity], ['response_minutes' => $response, 'resolve_minutes' => $resolve, 'business_hours' => $businessHours]);
        }

        foreach ([
            'Checking now' => "Hi, thanks for reporting this. We're checking it now and will update you here.",
            'Need more details' => 'Hi, could you send a screenshot of the error, the time it started, and which customers are affected?',
            'Please confirm fixed' => 'Hi, this should be working now. Could you check and let us know?',
            'Out of scope: physical' => "Hi, this looks like a physical line problem, which your field team handles. Our routers and servers look fine on our side. Reply here if it's still not working once the line is fixed.",
        ] as $title => $body) {
            CannedReply::firstOrCreate(compact('title'), compact('body'));
        }
    }
}

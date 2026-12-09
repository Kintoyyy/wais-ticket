<?php

namespace App\Services\LibreNms;

/** What exactly failed, such as one port or one disk. */
class Fault
{
    private const MOST = 5;

    private const MAX_LENGTH = 500;

    /**
     * Reads only these details, because LibreNMS sends device passwords along with them.
     *
     * @param  array<string, mixed>  $alert  as LibreNMS sent it. Older versions send no details.
     */
    public static function describe(array $alert): ?string
    {
        $details = $alert['details'] ?? null;
        $details = is_string($details) ? json_decode($details, true) : $details;
        $rows = is_array($details) && is_array($details['rule'] ?? null) ? array_filter($details['rule'], 'is_array') : [];
        $found = array_values(array_unique(array_filter(array_map(self::row(...), $rows))));

        if (! $found) {
            return null;
        }

        $more = count($found) - self::MOST;

        return mb_strimwidth(implode('; ', array_slice($found, 0, self::MOST)).($more > 0 ? " and {$more} more" : ''), 0, self::MAX_LENGTH, '…');
    }

    private static function row(array $row): ?string
    {
        $get = fn (string ...$names): string => collect($names)->map(fn (string $name) => is_scalar($row[$name] ?? null) ? trim(mb_scrub((string) $row[$name])) : '')->first(fn (string $value) => $value !== '', '');
        $say = fn (string $what, string $value): string => $value === '' ? $what : "{$what}: {$value}";
        $percent = fn (string $value): string => is_numeric($value) ? round((float) $value).'%' : '';
        $port = $get('ifName', 'ifDescr');
        $alias = $get('ifAlias');

        return match (true) {
            $port !== '' => $say("Port {$port}".($alias !== '' && $alias !== $port ? " ({$alias})" : ''), $get('ifOperStatus')),
            $get('bgpPeerIdentifier') !== '' => $say('BGP peer '.$get('bgpPeerIdentifier'), $get('bgpPeerState')),
            $get('service_type') !== '' => $say('Service '.$get('service_name', 'service_type'), $get('service_message')),
            $get('sensor_descr') !== '' => $say($get('sensor_descr').($get('sensor_class') !== '' ? ' ('.$get('sensor_class').')' : ''), $get('sensor_current')),
            $get('storage_descr') !== '' => $say('Disk '.$get('storage_descr'), $percent($get('storage_perc'))),
            $get('mempool_descr') !== '' => $say('Memory '.$get('mempool_descr'), $percent($get('mempool_perc'))),
            $get('processor_descr') !== '' => $say('Processor '.$get('processor_descr'), $percent($get('processor_usage'))),
            $get('app_type') !== '' => $say('App '.$get('app_type'), $get('app_state')),
            $get('status_reason') !== '' => 'No answer to '.strtoupper($get('status_reason')),
            default => null,
        };
    }
}

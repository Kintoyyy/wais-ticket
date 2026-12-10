<?php

namespace App\Services\LibreNms;

use App\Models\Asset;
use App\Models\LibrenmsConnection;
use App\Models\Site;
use Illuminate\Support\Facades\DB;

class DeviceSync
{
    public function run(LibrenmsConnection $connection): void
    {
        $client = new LibreNmsClient($connection);

        if (! $connection->api_style) {
            $client->connect();
        }

        $locations = $client->locations();
        $devices = collect($client->devices())->filter(fn (array $d) => isset($d['device_id']));

        if ($devices->isEmpty() && $connection->assets()->whereNull('archived_at')->exists()) {
            throw new LibreNmsException('LibreNMS listed no devices, so the existing ones were kept. Check what this token can see.');
        }

        DB::transaction(function () use ($connection, $locations, $devices): void {
            $sites = $this->saveSites($connection, $locations);
            $this->saveDevices($connection, $devices->all(), $sites);
            $connection->forceFill(['devices_synced_at' => now()])->save();
        });
    }

    /** @return array{id: array<int, int>, name: array<string, int>} our site IDs by LibreNMS location ID and name */
    private function saveSites(LibrenmsConnection $connection, array $locations): array
    {
        $sites = ['id' => [], 'name' => []];

        foreach ($locations as $location) {
            $name = trim((string) ($location['location'] ?? ''));

            if (! isset($location['id']) || $name === '') {
                continue;
            }

            $site = Site::updateOrCreate(
                ['librenms_connection_id' => $connection->id, 'librenms_location_id' => (int) $location['id']],
                [
                    'telco_id' => $connection->telco_id, 'name' => $this->text($name),
                    // Coordinates we entered here stay, unless LibreNMS has its own.
                    ...(is_numeric($location['lat'] ?? null) && is_numeric($location['lng'] ?? null)
                        ? ['lat' => $location['lat'], 'lng' => $location['lng']] : []),
                ],
            );
            $sites['id'][(int) $location['id']] = $site->id;
            $sites['name'][$name] = $site->id;
        }

        return $sites;
    }

    private function saveDevices(LibrenmsConnection $connection, array $devices, array $sites): void
    {
        $ours = [];

        foreach ($devices as $device) {
            $hostname = $this->text($device['hostname'] ?? null);
            $ip = (filter_var($device['ip'] ?? null, FILTER_VALIDATE_IP) ?: filter_var($hostname, FILTER_VALIDATE_IP)) ?: null;
            $this->adopt($connection, (int) $device['device_id'], $ip, array_filter([$hostname, $this->text($device['sysName'] ?? null)]));
            // Staff-owned fields (notes, in_scope) are deliberately left out so a sync never overwrites them.
            $asset = Asset::updateOrCreate(
                ['librenms_connection_id' => $connection->id, 'librenms_device_id' => (int) $device['device_id']],
                [
                    'telco_id' => $connection->telco_id,
                    'site_id' => $sites['id'][(int) ($device['location_id'] ?? 0)] ?? $sites['name'][trim((string) ($device['location'] ?? ''))] ?? null,
                    'name' => $this->nameOf($device, $hostname, $ip),
                    'hostname' => $hostname,
                    'sys_name' => $this->text($device['sysName'] ?? null),
                    'description' => $this->text($device['purpose'] ?? null),
                    'ip' => $ip,
                    'os' => $this->text($device['os'] ?? null),
                    'hardware' => $this->text($device['hardware'] ?? null),
                    'version' => $this->text($device['version'] ?? null),
                    'is_up' => isset($device['status']) ? (bool) (int) $device['status'] : null,
                    'archived_at' => null,
                ],
            );
            $ours[(int) $device['device_id']] = $asset->id;
        }

        foreach ($devices as $device) {
            $parent = $ours[(int) ($device['dependency_parent_id'] ?? 0)] ?? null;
            $id = $ours[(int) $device['device_id']];
            Asset::whereKey($id)->update(['parent_id' => $parent === $id ? null : $parent]);
        }

        $connection->assets()->whereNull('archived_at')->whereNotIn('id', array_values($ours))
            ->update(['archived_at' => now()]);
    }

    /** A device staff typed in before LibreNMS listed it becomes that device, so it keeps its notes and history. @param list<string> $names */
    private function adopt(LibrenmsConnection $connection, int $deviceId, ?string $ip, array $names): void
    {
        if ((! $ip && ! $names) || $connection->assets()->where('librenms_device_id', $deviceId)->exists()) {
            return;
        }

        $typedIn = fn () => Asset::where('telco_id', $connection->telco_id)->whereNull('librenms_device_id')->whereNull('archived_at');
        $matches = $ip ? $typedIn()->where('ip', $ip)->limit(2)->get() : collect();

        if ($matches->isEmpty()) {
            // A name alone counts only when it doesn't contradict the address.
            $matches = $typedIn()->whereIn('name', $names)->when($ip, fn ($query) => $query->whereNull('ip'))->limit(2)->get();
        }

        if ($matches->count() === 1) {
            $matches->first()->update(['librenms_connection_id' => $connection->id, 'librenms_device_id' => $deviceId]);
        }
    }

    /**
     * The name people know a device by. A display name or system name that is only the address says nothing,
     * so the next one is tried.
     *
     * @param  array<string, mixed>  $device
     */
    private function nameOf(array $device, ?string $hostname, ?string $ip): string
    {
        $isAddress = fn (?string $name) => $name === null || $name === $hostname || $name === $ip || filter_var($name, FILTER_VALIDATE_IP);

        return collect([$this->text($device['display'] ?? null), $this->text($device['sysName'] ?? null)])->first(fn (?string $name) => ! $isAddress($name))
            ?? $hostname ?? "Device {$device['device_id']}";
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) $value);

        // LibreNMS display templates such as "{{ $sysName }}" are not names.
        return $value === '' || str_contains($value, '{{') ? null : mb_substr($value, 0, 255);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Services\LibreNms\LibreNmsClient;
use App\Services\LibreNms\LibreNmsException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** A device's graph, fetched from the company's LibreNMS so that the browser never needs its token. */
class DeviceGraphController
{
    public const DAYS = [1 => 'Last day', 7 => 'Last week', 30 => 'Last month', 365 => 'Last year'];

    public function __invoke(Request $request, Asset $asset, string $type): Response
    {
        abort_unless($request->user()->canUseApp() && $request->user()->can('view', $asset), 403);
        abort_unless($asset->hasLiveMonitoring() && isset(LibreNmsClient::GRAPHS[$type]), 404);

        $days = (int) $request->query('days', 1);
        $isLarge = $request->boolean('large');

        try {
            $graph = (new LibreNmsClient($asset->getRelationValue('connection')))
                ->graph($asset->librenms_device_id, $type, isset(self::DAYS[$days]) ? $days : 1, $isLarge ? 1200 : 600, $isLarge ? 400 : 200);
        } catch (LibreNmsException) {
            abort(404);
        }

        // It may be an SVG from a server that isn't ours, so nothing in it may run.
        return response($graph['data'], 200, [
            'Content-Type' => $graph['type'],
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'Cache-Control' => 'private, max-age=60',
        ]);
    }
}

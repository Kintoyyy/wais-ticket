<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What a device shows after a push wakes it up. */
class LatestAlertController
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->canUseApp(), 403);

        $latest = $user->unreadNotifications()->first();
        $text = fn (?string $html) => html_entity_decode(strip_tags((string) $html), ENT_QUOTES);

        return response()->json($latest ? [
            'id' => $latest->id,
            'title' => $text($latest->data['title'] ?? null),
            'body' => $text($latest->data['body'] ?? null),
            'url' => $latest->data['actions'][0]['url'] ?? url($user->isStaff() ? '/admin' : '/portal'),
        ] : [])->header('Cache-Control', 'no-store');
    }
}

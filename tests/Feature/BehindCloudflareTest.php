<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

it('believes cloudflared about who is visiting, and nobody else', function (string $from, string $visitor, bool $isSecure) {
    Route::get('/who', fn (Request $request) => [$request->ip(), $request->isSecure()]);

    $this->get('http://tickets.example.com/who', ['REMOTE_ADDR' => $from, 'X-Forwarded-For' => '203.0.113.9, 172.18.0.1', 'X-Forwarded-Proto' => 'https'])
        ->assertExactJson([$visitor, $isSecure]);
})->with([
    'through cloudflared' => ['172.18.0.1', '203.0.113.9', true],
    'straight from the internet' => ['198.51.100.7', '198.51.100.7', false],
]);

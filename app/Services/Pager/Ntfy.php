<?php

namespace App\Services\Pager;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** The free app that rings our phones. Each person has a secret topic that only their phone listens to. See https://docs.ntfy.sh */
class Ntfy
{
    private const RING = 5;

    private const QUIET = 2;

    public static function newTopic(): string
    {
        return 'wais-'.Str::random(40);
    }

    /** Opens the topic in the app, on Android. */
    public static function link(string $topic): string
    {
        return 'ntfy://'.Str::after(config('services.ntfy.url'), '://')."/{$topic}?".http_build_query(['display' => config('app.name')]);
    }

    /** @param  list<array<string, mixed>>  $buttons */
    public function ring(string $topic, string $title, string $message, array $buttons = []): void
    {
        // Nothing here opens or removes the alert by itself: on Android the sound only stops when a person swipes it away.
        $this->send($topic, $title, $message, self::RING, ['rotating_light'], $buttons);
    }

    /** Without a sound. */
    public function tell(string $topic, string $title, string $message): void
    {
        $this->send($topic, $title, $message, self::QUIET, ['white_check_mark']);
    }

    /**
     * @param  list<string>  $tags
     * @param  list<array<string, mixed>>  $buttons
     */
    private function send(string $topic, string $title, string $message, int $priority, array $tags, array $buttons = []): void
    {
        // Errors are rethrown without the topic, which is secret.
        try {
            $response = Http::connectTimeout(4)->timeout(8)->withOptions(['allow_redirects' => false])->post(config('services.ntfy.url'), array_filter([
                'topic' => $topic,
                'title' => mb_substr($title, 0, 200),
                'message' => mb_substr($message, 0, 800),
                'priority' => $priority,
                'tags' => $tags,
                'actions' => $buttons,
            ]));
        } catch (ConnectionException) {
            throw new PagerException('Could not reach ntfy.');
        }

        if ($response->status() === 429) {
            throw new PagerException('ntfy\'s free limit is used up for now.', refused: true);
        }

        if (! $response->successful() || ! $response->json('id')) {
            throw new PagerException("ntfy had a problem (HTTP {$response->status()}).", refused: ! $response->serverError());
        }
    }
}

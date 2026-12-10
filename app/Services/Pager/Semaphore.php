<?php

namespace App\Services\Pager;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Text messages to Philippine mobile numbers, through Semaphore. See https://semaphore.co/docs
 * Alerts use the priority route, which skips Semaphore's queue and costs 2 credits per 160 characters.
 */
class Semaphore
{
    public const URL = 'https://api.semaphore.co/api/v4';

    /**
     * One text part. The priority route costs 2 credits per part, so every alert costs 2 credits.
     * Only plain characters keep a part at 160; one emoji or curly quote would cut it to 70.
     */
    public const MAX_LENGTH = 160;

    /** GSM characters that take two places in a text, swapped for ones that take one. */
    private const WIDE = ['[' => '(', ']' => ')', '{' => '(', '}' => ')', '~' => '-', '|' => '/', '\\' => '/', '^' => '', '`' => "'"];

    public static function enabled(): bool
    {
        return filled(config('services.semaphore.key'));
    }

    /** A mobile number as Semaphore wants it, such as 639171234567, or null when it isn't one. */
    public static function number(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);

        return match (true) {
            (bool) preg_match('/^639\d{9}$/', $digits) => $digits,
            (bool) preg_match('/^09\d{9}$/', $digits) => '63'.substr($digits, 1),
            (bool) preg_match('/^9\d{9}$/', $digits) => '63'.$digits,
            default => null,
        };
    }

    /** Plain characters only, so a text part holds the full 160. */
    public static function plain(string $text): string
    {
        $text = strtr(Str::ascii($text), self::WIDE);

        return trim(preg_replace(['/[^\x20-\x7E\n]/', '/[ \t]+/'], ['', ' '], $text));
    }

    /** Cut to one text part, so it never costs more than 2 credits. */
    public static function fit(string $text, int $length = self::MAX_LENGTH): string
    {
        $text = self::plain($text);

        return strlen($text) <= $length ? $text : rtrim(substr($text, 0, max(0, $length - 3))).'...';
    }

    /** @throws PagerException */
    public function send(string $number, string $message): void
    {
        // Semaphore silently drops texts that start with "TEST".
        $message = self::fit(preg_replace('/^\s*test\b/i', 'Check:', $message));

        $response = $this->call(fn (PendingRequest $http) => $http->asForm()->post(self::URL.'/priority', array_filter([
            'apikey' => config('services.semaphore.key'),
            'number' => $number,
            'message' => $message,
            'sendername' => config('services.semaphore.sender'),
        ])));

        $sent = $response->json('0');

        if (! is_array($sent) || ! isset($sent['message_id'])) {
            throw new PagerException('Semaphore did not send it: '.$this->reason($response->json()), refused: true);
        }

        if (strcasecmp((string) ($sent['status'] ?? ''), 'Failed') === 0) {
            throw new PagerException('The mobile network refused the text.', refused: true);
        }
    }

    /** What is left on the account. Semaphore allows this twice a minute. @throws PagerException */
    public function credits(): ?float
    {
        $balance = $this->call(fn (PendingRequest $http) => $http->get(self::URL.'/account', ['apikey' => config('services.semaphore.key')]))->json('credit_balance');

        return is_numeric($balance) ? (float) $balance : null;
    }

    /** @param  callable(PendingRequest): Response  $request */
    private function call(callable $request): Response
    {
        // Errors are rethrown without the URL or the body, which carry the API key.
        try {
            $response = $request(Http::acceptJson()->connectTimeout(5)->timeout(15)->withOptions(['allow_redirects' => false]));
        } catch (ConnectionException) {
            throw new PagerException('Could not reach Semaphore.');
        }

        if ($response->status() === 401 || $response->status() === 403) {
            throw new PagerException('Semaphore refused the API key.', refused: true);
        }

        if ($response->status() === 429) {
            throw new PagerException('Semaphore is getting too many requests. It tries again shortly.');
        }

        if (! $response->successful()) {
            throw new PagerException("Semaphore had a problem (HTTP {$response->status()}): {$this->reason($response->json())}", refused: $response->clientError());
        }

        return $response;
    }

    /** Semaphore's own words, which never contain the key. */
    private function reason(mixed $body): string
    {
        $words = collect(is_array($body) ? $body : [$body])->flatten()->filter(fn ($value) => is_string($value) && ! str_contains($value, (string) config('services.semaphore.key')))->take(3)->implode(' ');

        return Str::limit($words !== '' ? $words : 'no reason given', 200);
    }
}

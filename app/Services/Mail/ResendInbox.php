<?php

namespace App\Services\Mail;

use App\Services\Tickets\TicketService;
use DirectoryTree\ImapEngine\FileMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

use function Illuminate\Support\defer;

/** Our support inbox, which Resend keeps. See https://resend.com/docs/api-reference/inboxes/list-threads */
class ResendInbox
{
    public const FOLDERS = ['inbox' => 'Inbox', 'sent' => 'Sent', 'archive' => 'Archive', 'spam' => 'Spam', 'trash' => 'Trash'];

    public const MAX_BYTES = 25 * 1024 * 1024;

    private const API = 'https://api.resend.com';

    /** Several people look at the same list, and Resend only allows so many questions. */
    private const REMEMBER_SECONDS = 15;

    private const VERSION = 'inbox.version';

    public static function isOn(): bool
    {
        return filled(config('services.resend.inbox')) && self::hasKey();
    }

    public static function hasKey(): bool
    {
        return filled(config('mail.mailers.resend.password'));
    }

    /**
     * Outbound emails recorded by Resend, newest first.
     *
     * @return array{data: list<array<string, mixed>>, has_more: bool}
     */
    public function sentEmails(?string $after = null, ?string $before = null, int $limit = 50, bool $fresh = false): array
    {
        $query = array_filter(['limit' => max(1, min(100, $limit)), 'after' => $after, 'before' => $before]);
        $key = 'resend.sent.'.md5(json_encode([substr((string) config('mail.mailers.resend.password'), -8), $query]));

        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, self::REMEMBER_SECONDS, function () use ($query): array {
            $body = $this->check($this->get('/emails', $query));

            return [
                'data' => array_values($body['data'] ?? []),
                'has_more' => (bool) ($body['has_more'] ?? false),
            ];
        });
    }

    /** Full details (including HTML/text body) of a single sent email from Resend. @return array<string, mixed> */
    public function sentEmail(string $id): array
    {
        $key = 'resend.sent.one.'.md5(substr((string) config('mail.mailers.resend.password'), -8).':'.$id);

        return Cache::remember($key, 60, fn () => $this->check($this->get('/emails/'.urlencode($id))));
    }

    /** "Ana Cruz <ana@example.com>" becomes ["Ana Cruz", "ana@example.com"]. @return array{string, string} */
    public static function person(?string $address): array
    {
        $address = trim((string) $address);
        $email = strtolower(trim(str_contains($address, '<') ? Str::between($address, '<', '>') : $address));

        return [trim(Str::before($address, '<'), " \"'") ?: $email, $email];
    }

    /** @return array<string, mixed> its address, and how many are unread */
    public function details(): array
    {
        return $this->ask('get', '');
    }

    /** @return array{data: list<array<string, mixed>>, has_more: bool} newest first */
    public function threads(string $folder = 'inbox', string $search = '', ?string $after = null, int $limit = 30): array
    {
        [$path, $query] = $this->listing($folder, $search, $after, $limit);

        return $this->remember('threads', $query, fn () => $this->ask('get', $path, $query));
    }

    /** Asks for the list and the open conversation at the same time, instead of one after the other. */
    public function prefetch(string $folder, string $search, ?string $thread): void
    {
        [$path, $query] = $this->listing($folder, $search);
        $wanted = array_filter([
            $this->cacheKey('threads', $query) => [$path, $query],
            $this->cacheKey('emails', [$thread]) => $thread ? ["/threads/{$thread}/emails", ['limit' => 100]] : null,
        ]);
        $wanted = array_filter($wanted, fn (string $key) => ! Cache::has($key), ARRAY_FILTER_USE_KEY);

        if (count($wanted) < 2) {
            return;
        }

        try {
            $answers = Http::pool(fn (Pool $pool) => collect($wanted)->map(fn (array $ask, string $key) => $pool->as($key)
                ->withToken((string) config('mail.mailers.resend.password'))->acceptJson()->connectTimeout(5)->timeout(15)
                ->get(self::API.'/inboxes/'.config('services.resend.inbox').$ask[0], $ask[1]))->values()->all());
        } catch (ConnectionException) {
            return;
        }

        foreach ($answers as $key => $answer) {
            // Anything that went wrong is asked again the usual way, which explains it.
            if ($answer instanceof Response && $answer->successful()) {
                Cache::put($key, $answer->json() ?? [], self::REMEMBER_SECONDS);
            }
        }
    }

    /** @return list<array<string, mixed>> oldest first */
    public function emails(string $thread): array
    {
        return $this->remember('emails', [$thread], fn () => $this->ask('get', "/threads/{$thread}/emails", ['limit' => 100]))['data'];
    }

    /** @return array<string, mixed> */
    public function thread(string $thread): array
    {
        return $this->remember('thread', [$thread], fn () => $this->ask('get', "/threads/{$thread}"));
    }

    public function move(string $thread, string $folder): void
    {
        $this->change('patch', "/threads/{$thread}", ['folder' => $folder]);
    }

    public function markRead(string $thread, bool $read = true): void
    {
        $this->change('patch', "/threads/{$thread}", ['read' => $read]);
    }

    /** Done after the page is sent, so nobody waits for it. The list catches up within seconds. */
    public function markReadLater(string $thread): void
    {
        defer(function () use ($thread): void {
            try {
                $this->ask('patch', "/threads/{$thread}", ['read' => true]);
            } catch (InboxException) {
                // It just stays unread.
            }
        });
    }

    /**
     * @param  list<string>  $cc
     * @param  array<string, string>  $files  stored path => name
     */
    public function reply(string $thread, string $email, string $body, array $cc, array $files, string $key): void
    {
        $this->change('post', "/threads/{$thread}/emails/{$email}/reply", [...$this->content($body, $files), ...array_filter(['cc' => $cc])], $key);
    }

    /** @param  list<string>  $to */
    public function forward(string $thread, string $email, array $to, ?string $note, string $key): void
    {
        $this->change('post', "/threads/{$thread}/emails/{$email}/forward", ['to' => $to, ...(filled($note) ? $this->content($note) : [])], $key);
    }

    /**
     * Starts a new conversation.
     *
     * @param  list<string>  $to
     * @param  list<string>  $cc
     * @param  array<string, string>  $files  stored path => name
     */
    public function compose(array $to, array $cc, string $subject, string $body, array $files, string $key): void
    {
        $draft = $this->change('post', '/drafts', ['to' => $to, 'subject' => $subject, ...$this->content($body, $files), ...array_filter(['cc' => $cc])], "{$key}-draft")['id'];
        $this->change('post', "/drafts/{$draft}/send", [], "{$key}-send");
    }

    /** Everything about one email, including who really sent it. @param array<string, mixed> $email as listed in its thread */
    public function read(string $thread, array $email): IncomingEmail
    {
        $response = $this->get("/emails/receiving/{$email['id']}");

        if ($response->notFound()) {
            return $this->summary($thread, $email);
        }

        $full = $this->check($response);
        $raw = $this->send(fn () => Http::connectTimeout(5)->timeout(45)->get($full['raw']['download_url']));

        if ($raw->failed()) {
            throw new InboxException('Resend could not hand over this email. Try again in a moment.');
        }

        return IncomingEmail::fromImap(new FileMessage($raw->body()), isForged: ($full['authentication']['dmarc'] ?? null) === 'fail', resendId: $email['id'], threadId: $thread);
    }

    /** @return array{name: string, url: string} where to download it for the next few minutes */
    public function file(string $email, string $file): array
    {
        $response = $this->get("/emails/receiving/{$email}/attachments/{$file}");

        // Emails we sent are kept somewhere else.
        $found = $this->check($response->notFound() ? $this->get("/emails/{$email}/attachments/{$file}") : $response);

        return ['name' => (string) ($found['filename'] ?? 'attachment'), 'url' => $found['download_url']];
    }

    /** Without the original, we can't check the sender, so a person has to decide what to do with it. @param array<string, mixed> $email */
    private function summary(string $thread, array $email): IncomingEmail
    {
        [$name, $from] = self::person($email['from'] ?? '');

        return new IncomingEmail(
            messageId: IncomingEmail::shortId($email['message_id'] ?? '', $email['id']),
            fromEmail: $from, fromName: $name, subject: trim((string) ($email['subject'] ?? '')) ?: '(no subject)',
            body: IncomingEmail::plainText($email['text'] ?? '', $email['html'] ?? ''),
            failedChecks: true, resendId: $email['id'], threadId: $thread,
        );
    }

    /**
     * @param  array<string, string>  $files  stored path => name
     * @return array<string, mixed>
     */
    private function content(string $body, array $files = []): array
    {
        $disk = Storage::disk(TicketService::ATTACHMENT_DISK);

        if (array_sum(array_map($disk->size(...), array_keys($files))) > self::MAX_BYTES) {
            throw new InboxException('The files are too big. Together they can be up to 25 MB.');
        }

        return array_filter([
            'text' => $body,
            'html' => '<div style="font-family:sans-serif;font-size:15px;line-height:1.5">'.nl2br(e($body)).'</div>',
            'attachments' => array_map(fn (string $path) => ['filename' => $files[$path], 'content' => base64_encode($disk->get($path)), 'content_type' => $disk->mimeType($path) ?: 'application/octet-stream'], array_keys($files)),
        ]);
    }

    /** @return array{string, array<string, mixed>} */
    private function listing(string $folder, string $search, ?string $after = null, int $limit = 30): array
    {
        $query = array_filter(['folders' => $folder, 'query' => mb_substr(trim($search), 0, 256), 'after' => $after, 'limit' => $limit]);

        return ['/threads'.(isset($query['query']) ? '/search' : ''), $query];
    }

    private function cacheKey(string $what, array $about): string
    {
        return "inbox.{$what}.".md5(json_encode([config('services.resend.inbox'), Cache::get(self::VERSION), $about]));
    }

    private function remember(string $what, array $about, callable $ask): array
    {
        return Cache::remember($this->cacheKey($what, $about), self::REMEMBER_SECONDS, $ask);
    }

    private function change(string $method, string $path, array $data, ?string $key = null): array
    {
        try {
            return $this->ask($method, $path, $data, $key);
        } finally {
            Cache::forever(self::VERSION, (string) Str::ulid());
        }
    }

    private function ask(string $method, string $path, array $data = [], ?string $key = null): array
    {
        $path = '/inboxes/'.config('services.resend.inbox').$path;

        return $this->check($method === 'get' ? $this->get($path, $data) : $this->send(fn () => Http::withToken((string) config('mail.mailers.resend.password'))
            ->acceptJson()->connectTimeout(5)->timeout(60)->withHeaders(array_filter(['Idempotency-Key' => $key]))->send(strtoupper($method), self::API.$path, $data ? ['json' => $data] : [])));
    }

    private function get(string $path, array $query = []): Response
    {
        return $this->send(fn () => Http::withToken((string) config('mail.mailers.resend.password'))->acceptJson()->connectTimeout(5)->timeout(15)
            // It allows ten questions a second.
            ->retry(3, 400, fn ($e) => $e instanceof RequestException && $e->response->status() === 429, throw: false)
            ->get(self::API.$path, $query));
    }

    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            throw new InboxException('Resend did not answer. Try again in a moment.');
        }
    }

    private function check(Response $response): array
    {
        if ($response->successful()) {
            return $response->json() ?? [];
        }

        $said = Str::limit((string) $response->json('message'), 200);

        throw new InboxException(match (true) {
            in_array($response->status(), [401, 403], true) || str_contains($said, 'API key') => trim("The Resend API key in Settings doesn't work here. It needs full access. {$said}"),
            $response->status() === 404 => 'Resend can\'t find that. It may have been deleted, or the inbox ID in Settings is wrong.',
            str_contains((string) $response->json('name'), 'quota') => 'You have used up your Resend emails for now.',
            $response->status() === 429 => 'Resend is busy. Try again in a moment.',
            default => 'Resend said no. '.($said ?: "Error {$response->status()}."),
        });
    }
}

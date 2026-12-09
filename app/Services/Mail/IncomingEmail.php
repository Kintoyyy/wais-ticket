<?php

namespace App\Services\Mail;

use DirectoryTree\ImapEngine\MessageInterface;

/** One email, reduced to what we need from it. */
readonly class IncomingEmail
{
    /** @param  list<array{name: string, contents: string}>  $files */
    public function __construct(
        public string $messageId,
        public string $fromEmail,
        public ?string $fromName,
        public string $subject,
        public string $body,
        public string $references = '',
        public bool $automatic = false,
        public bool $failedChecks = false,
        public array $files = [],
        public ?string $resendId = null,
        public ?string $threadId = null,
    ) {}

    public static function fromImap(MessageInterface $message, bool $isForged = false, ?string $resendId = null, ?string $threadId = null): self
    {
        $header = fn (string $name): string => (string) $message->header($name)?->getRawValue();
        $auto = strtolower(trim($header('Auto-Submitted')));

        return new self(
            messageId: self::idOf($message),
            fromEmail: strtolower(trim((string) $message->from()?->email())),
            fromName: $message->from()?->name() ?: null,
            subject: trim((string) $message->subject()) ?: '(no subject)',
            body: self::plainText($message->text(), $message->html()),
            references: $header('In-Reply-To').' '.$header('References'),
            automatic: ($auto !== '' && $auto !== 'no')
                || in_array(strtolower(trim($header('Precedence'))), ['bulk', 'junk', 'list', 'auto_reply'], true)
                || $header('X-Autoreply') !== '' || $header('List-Id') !== ''
                || trim($header('Return-Path')) === '<>',
            // Our own mail server's verdict that the sender's address is forged; it is always the topmost.
            failedChecks: $isForged || preg_match('/\bdmarc=fail\b/i', $header('Authentication-Results')) === 1,
            files: array_map(fn ($file) => ['name' => (string) ($file->filename() ?: 'attachment'), 'contents' => $file->contents()], $message->attachments()),
            resendId: $resendId,
            threadId: $threadId,
        );
    }

    public static function idOf(MessageInterface $message): string
    {
        return self::shortId((string) $message->messageId(), $message->header('From')?->getRawValue().$message->header('Date')?->getRawValue().$message->subject());
    }

    /** Too long for the column, or missing: any stable stand-in will do. */
    public static function shortId(string $id, string $otherwise): string
    {
        $id = trim($id, " <>\t\r\n");

        return $id !== '' && strlen($id) <= 200 ? $id : 'sha-'.sha1($id !== '' ? $id : $otherwise);
    }

    /** What the sender typed, without the conversation quoted below it. */
    public function reply(): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $this->body);
        $parts = preg_split('/^[ \t>]*(?:'.preg_quote(InboundMail::MARKER, '/').'|-{2,}\s*Original Message\s*-{2,}|On .{5,200}(?:\n.{0,100})?wrote:\s*$|From:\s.+\n(?:Sent|Date):\s)/mi', $text, 2);
        $typed = trim(preg_replace('/^>.*$/m', '', $parts[0] ?? ''));

        return $typed !== '' ? $typed : trim($text);
    }

    public static function plainText(?string $text, ?string $html): string
    {
        $text = trim((string) $text);

        if ($text === '') {
            $html = preg_replace('#<(style|script|head)\b.*?</\1>#si', '', (string) $html);
            $html = preg_replace('#<br\s*/?>|</(p|div|tr|li|h\d)>#i', "\n", (string) $html);
            $text = trim(preg_replace("/\n{3,}/", "\n\n", html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        }

        return mb_substr(mb_scrub($text, 'UTF-8'), 0, 20000);
    }
}

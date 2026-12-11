<?php

namespace App\Services\Mail;

use App\Models\Ticket;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Mime\Email;

/** Shared formatting, threading, and cooldown rules for staff ticket emails. */
class TicketEmail
{
    /** Avoids emailing the same staff member twice about the same ticket within this window. */
    public const COOLDOWN_MINUTES = 30;

    /** Avoids emailing a client repeatedly while staff are actively chatting on the same ticket. */
    public const COMPANY_REPLY_COOLDOWN_MINUTES = 15;

    /** Short wait before sending a client reply email so back-to-back chat bubbles combine into one email, and online clients who already read it aren't emailed at all. */
    public const COMPANY_REPLY_BATCH_MINUTES = 2;

    public static function subject(Ticket $ticket): string
    {
        return "[{$ticket->number}] {$ticket->subject}";
    }

    public static function thread(int $ticketId): string
    {
        return "wt-{$ticketId}.staff";
    }

    /** Returns true once per cooldown window for a given ticket and recipient. */
    public static function claimCooldown(int $ticketId, int $userId, int $minutes = self::COOLDOWN_MINUTES): bool
    {
        return Cache::add("mail:ticket:{$ticketId}:{$userId}", true, now()->addMinutes($minutes));
    }

    /** Returns true once per cooldown window for a client reply email on this ticket. */
    public static function claimCompanyReplyCooldown(int $ticketId, int $userId, int $minutes = self::COMPANY_REPLY_COOLDOWN_MINUTES): bool
    {
        $epoch = (int) Cache::get("mail:company-reply:v:{$ticketId}", 0);

        return Cache::add("mail:company-reply:{$ticketId}:{$epoch}:{$userId}", true, now()->addMinutes($minutes));
    }

    /** Lets the next staff reply email the company after the company writes back. */
    public static function resetCompanyReplyCooldown(int $ticketId): void
    {
        $key = "mail:company-reply:v:{$ticketId}";

        Cache::put($key, ((int) Cache::get($key, 0)) + 1, now()->addDay());
    }

    public static function addHeaders(Email $email, ?string $thread = null): void
    {
        if ($thread) {
            $host = str(config('support.email'))->after('@')->value() ?: 'localhost';
            $messageId = "{$thread}@{$host}";
            $email->getHeaders()->addIdHeader('In-Reply-To', $messageId);
            $email->getHeaders()->addIdHeader('References', $messageId);
        }

        $email->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
        $email->getHeaders()->addTextHeader('X-Auto-Response-Suppress', 'All');
    }

    /**
     * Structured ticket metadata for the email summary table.
     *
     * @return array<string, string>
     */
    public static function meta(Ticket $ticket): array
    {
        $ticket->loadMissing(['telco', 'assignee', 'site', 'asset', 'requester']);

        $reporter = $ticket->requester?->name ?: $ticket->contact_name;

        return array_filter([
            'Ticket' => $ticket->number,
            'Company' => $ticket->telco?->name,
            'Severity' => $ticket->severity->getLabel(),
            'Status' => $ticket->status->getLabel(),
            'Source' => $ticket->source->getLabel(),
            'Device' => $ticket->asset?->traceName(),
            'Site' => $ticket->site?->name,
            'Affected' => $ticket->subscribers_affected ? number_format($ticket->subscribers_affected).' subscribers' : null,
            'Reported by' => $reporter,
            'Assigned to' => $ticket->assignee?->name ?? 'Unassigned',
            'Opened' => $ticket->created_at ? self::formatTime($ticket->created_at).' ('.$ticket->created_at->diffForHumans().')' : null,
            'Reply due' => ! $ticket->first_responded_at && $ticket->response_due_at ? self::formatTime($ticket->response_due_at) : null,
            'Fix due' => $ticket->status->isActive() && $ticket->resolve_due_at ? self::formatTime($ticket->resolve_due_at) : null,
        ], fn (?string $value): bool => filled($value));
    }

    public static function description(Ticket $ticket): ?string
    {
        $text = trim((string) $ticket->description);

        return $text !== '' ? str($text)->limit(600)->value() : null;
    }

    /**
     * Most recent message on the ticket, if any.
     *
     * @return ?array{author: string, time: string, body: string}
     */
    public static function latestUpdate(Ticket $ticket): ?array
    {
        $message = $ticket->messages()->whereNull('unsent_at')->with('user')->latest('id')->first();

        if (! $message || blank($message->body)) {
            return null;
        }

        $author = $message->user?->name ?? ($message->channel === 'librenms' ? 'LibreNMS' : config('app.name'));

        return [
            'author' => $message->is_internal ? "{$author} (internal note)" : $author,
            'time' => $message->created_at ? self::formatTime($message->created_at) : '',
            'body' => str(trim($message->body))->limit(350)->value(),
        ];
    }

    public static function staffFooter(): string
    {
        return 'You can choose which emails you get on your Profile page in '.config('app.name').'.';
    }

    private static function formatTime(CarbonInterface $time): string
    {
        return $time->copy()->timezone(config('app.display_timezone', 'Asia/Manila'))->format('M j, g:i A');
    }
}

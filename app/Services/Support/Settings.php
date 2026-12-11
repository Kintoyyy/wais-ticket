<?php

namespace App\Services\Support;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** What admins change on the Settings pages. Anything they haven't changed still comes from .env. */
class Settings
{
    /** The only config values that can be changed this way. */
    public const KEYS = [
        'app.name', 'app.display_timezone', 'app.require_staff_mfa',
        'mail.default', 'mail.mailers.smtp.host', 'mail.mailers.smtp.port', 'mail.mailers.smtp.username', 'mail.from.address', 'mail.from.name',
        'imap.mailboxes.default.host', 'imap.mailboxes.default.port', 'imap.mailboxes.default.username',
        'services.ntfy.url', 'services.resend.inbox', 'services.ai.enabled', 'services.ai.base_url', 'services.ai.model', 'services.ai.companies', 'services.ai.instructions', 'services.ai.daily_check', 'services.ai.check_at',
        'support.email', 'support.email_companies', 'support.urgent_emails', 'support.ticket_emails', 'support.monthly_reports', 'support.payment_reminders',
        'support.billing.company_emails', 'support.billing.days_before', 'support.billing.payment_details', 'support.billing.email_receipts', 'support.billing.business_address', 'support.billing.business_tin', 'support.billing.receipt_title', 'support.billing.ways_to_pay',
        'support.business.days', 'support.business.start', 'support.business.end',
        'support.tickets.auto_assign', 'support.tickets.auto_close_days', 'support.tickets.reopen_days',
        'support.pager.enabled', 'support.pager.partial', 'support.pager.librenms', 'support.pager.audience', 'support.pager.escalate_minutes', 'support.pager.give_up_hours', 'support.pager.steps', 'services.semaphore.sender', 'services.telegram.group_chat_id',
        'support.late.warn_percent', 'support.late.repeat_minutes', 'support.late.repeats',
        'support.passwords.min', 'support.passwords.temporary_days',
        'support.backup.at', 'support.backup.keep_days', 'services.cloudflare.account_id', 'support.briefing.at', 'support.audit.keep_days',
        ...self::SECRETS,
    ];

    /** Saved, but never shown again. */
    public const SECRETS = [
        'mail.mailers.smtp.password', 'mail.mailers.resend.password', 'imap.mailboxes.default.password', 'services.ai.key', 'services.telegram.bot_token', 'services.semaphore.key', 'support.backup.password', 'services.cloudflare.token',
    ];

    /** @var array<string, mixed> */
    private array $applied = [];

    /** Settings saved under a different APP_KEY, so nobody can read them any more. @var list<string> */
    private array $unreadable = [];

    public function apply(): void
    {
        try {
            $saved = Setting::whereIn('key', self::KEYS)->get();
        } catch (Throwable) {
            // The database isn't set up yet, or can't be reached. Whatever needs it next will say so.
            return;
        }

        $values = $this->unreadable = [];

        foreach ($saved as $setting) {
            try {
                $values[$setting->key] = $setting->value;
            } catch (DecryptException) {
                $this->unreadable[] = $setting->key;
            }
        }

        if ($values !== $this->applied) {
            config($this->applied = $values);

            // It keeps the mail server it was first given.
            if (app()->resolved('mail.manager')) {
                Mail::forgetMailers();
            }
        }
    }

    /** @param  array<string, mixed>  $values  By config key. */
    public function save(array $values, User $actor): void
    {
        if (! $actor->isAdmin()) {
            throw new AuthorizationException;
        }

        $changed = Arr::where(Arr::only($values, self::KEYS), fn (mixed $value, string $key) => ! $this->isSame($value, config($key)));

        DB::transaction(function () use ($changed, $actor): void {
            // Replaced rather than updated, because comparing with an unreadable one fails.
            Setting::whereIn('key', array_keys($changed))->delete();

            foreach ($changed as $key => $value) {
                Setting::create(['key' => $key, 'value' => $value, 'user_id' => $actor->id]);
            }
        });

        $this->apply();
    }

    /** @return list<string> */
    public function unreadable(): array
    {
        return $this->unreadable;
    }

    /** .env gives numbers as text. */
    private function isSame(mixed $new, mixed $old): bool
    {
        return is_bool($new) || is_array($new) ? $new === $old : $new === $old || (is_scalar($old) && is_scalar($new) && (string) $new === (string) $old);
    }
}

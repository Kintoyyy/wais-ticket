<?php

namespace App\Services\Audit;

use App\Models\Asset;
use App\Models\AuditLog;
use App\Models\Escalation;
use App\Models\InboundEmail;
use App\Models\LibrenmsConnection;
use App\Models\MonitorAlert;
use App\Models\PagerCall;
use App\Models\Setting;
use App\Models\Site;
use App\Models\Telco;
use App\Models\TicketRead;
use App\Models\ToolConnection;
use App\Models\User;
use App\Services\Support\Settings;
use App\Services\Support\ViewAs;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writes the audit log: every change people make to a record, sign-ins, and deletions done in bulk.
 * Passwords, tokens and secrets are never written, only that they changed.
 */
class Audit
{
    /** Changes nobody needs to read about. */
    private const IGNORED = ['created_at', 'updated_at', 'remember_token', 'last_seen_at', 'guide_seen_at'];

    /** Records that change on their own all day, such as from LibreNMS. Only what people do to them is kept. */
    private const BACKGROUND = [
        MonitorAlert::class, Asset::class, Site::class, LibrenmsConnection::class,
        ToolConnection::class, PagerCall::class, Escalation::class, InboundEmail::class,
    ];

    /** Never logged: the log itself, and who has read what. */
    private const SKIPPED = [AuditLog::class, TicketRead::class];

    private const LONGEST = 2000;

    /** Whether to stop for a moment, such as while the log is being written. */
    private static bool $paused = false;

    /** Called for every model event. @param  'created'|'updated'|'deleted'|'restored'|'forceDeleted'  $action */
    public function model(string $action, Model $model): void
    {
        if (self::$paused || in_array($model::class, self::SKIPPED, true) || ! str_starts_with($model::class, 'App\\Models\\')) {
            return;
        }

        // Background work on records that change on their own is noise; people's changes always count.
        if (! Auth::check() && in_array($model::class, self::BACKGROUND, true)) {
            return;
        }

        $changes = match ($action) {
            'updated' => $this->updates($model),
            'created' => $this->values($model, $model->getAttributes()),
            'deleted', 'forceDeleted' => $this->values($model, $model->getRawOriginal()),
            default => [],
        };

        if ($action === 'updated' && $changes === []) {
            return;
        }

        $this->record($action, $model, $changes);
    }

    /**
     * Adds one line to the log.
     *
     * @param  array<string, mixed>  $changes
     */
    public function record(string $action, ?Model $subject = null, array $changes = [], ?string $note = null, ?int $telcoId = null, ?User $user = null, ?string $label = null): void
    {
        $user ??= Auth::user();
        $request = app()->runningInConsole() ? null : request();
        // An admin viewing as someone: both names, so nobody is blamed for what the admin did.
        $admin = $user && $user->is(Auth::user()) ? app(ViewAs::class)->admin() : null;

        self::$paused = true;

        try {
            AuditLog::create([
                'user_id' => $admin?->getKey() ?? $user?->getKey(), 'user_name' => $admin ? "{$admin->name}, viewing as {$user->name}" : $user?->name,
                'action' => $action,
                'subject_type' => $subject ? class_basename($subject) : null,
                'subject_id' => $subject?->getKey(),
                'subject_label' => $label ?? ($subject ? $this->label($subject) : null),
                'telco_id' => $telcoId ?? $this->telcoOf($subject),
                'changes' => $changes ?: null,
                'note' => $note ? Str::limit($note, 490) : null,
                'ip' => $request?->ip(),
                'user_agent' => $request ? Str::limit((string) $request->userAgent(), 250, '') : null,
                // Without the query: signed links carry their key there.
                'url' => $request ? Str::limit($this->pageOf($request), 250, '') : (app()->runningInConsole() ? 'console: '.Str::limit(implode(' ', array_slice($_SERVER['argv'] ?? [], 1)), 230, '') : null),
            ]);
        } catch (Throwable $e) {
            // The log must never stop the work it records.
            report($e);
        } finally {
            self::$paused = false;
        }
    }

    /** The page the person was on. Buttons on a page all post to Livewire, so its address says nothing. */
    private function pageOf(Request $request): string
    {
        $referer = (string) $request->headers->get('referer');

        if (str_starts_with($request->path(), 'livewire') && $referer !== '' && parse_url($referer, PHP_URL_HOST) === $request->getHost()) {
            return '/'.ltrim((string) parse_url($referer, PHP_URL_PATH), '/');
        }

        return $request->method().' /'.ltrim($request->path(), '/');
    }

    /** @return array<string, array{old: mixed, new: mixed}> */
    private function updates(Model $model): array
    {
        $changes = [];

        foreach (array_keys($model->getChanges()) as $key) {
            if (in_array($key, self::IGNORED, true)) {
                continue;
            }

            $isSettingValue = $model instanceof Setting && $key === 'value';
            $old = $this->clean($isSettingValue ? $model->getOriginal('value') : $model->getRawOriginal($key));
            $new = $this->clean($isSettingValue ? $model->value : ($model->getAttributes()[$key] ?? null));

            if ($this->isSecret($model, $key)) {
                $changes[$key] = ['old' => '(hidden)', 'new' => '(hidden)'];
            } elseif ($old != $new) {
                $changes[$key] = ['old' => $old, 'new' => $new];
            }
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function values(Model $model, array $attributes): array
    {
        $values = [];

        foreach ($attributes as $key => $value) {
            if (in_array($key, self::IGNORED, true) || $key === $model->getKeyName() || $value === null || $value === '') {
                continue;
            }

            // A setting's value is stored encrypted; the readable one is wanted here.
            $value = $model instanceof Setting && $key === 'value' ? $model->getOriginal('value') ?? $model->value : $value;
            $values[$key] = $this->isSecret($model, $key) ? '(hidden)' : $this->clean($value);
        }

        return $values;
    }

    private function isSecret(Model $model, string $key): bool
    {
        if ($model instanceof Setting) {
            return $key === 'value' && in_array($model->key, Settings::SECRETS, true);
        }

        return in_array($key, $model->getHidden(), true) || str_starts_with((string) ($model->getCasts()[$key] ?? ''), 'encrypted')
            || (bool) preg_match('/(^|_)password$|token|secret|recovery_codes/i', $key);
    }

    private function clean(mixed $value): mixed
    {
        if (is_string($value) && json_validate($value) && in_array($value[0] ?? '', ['[', '{'], true)) {
            $value = json_decode($value, true);
        }

        return is_string($value) ? Str::limit($value, self::LONGEST) : $value;
    }

    private function label(Model $model): ?string
    {
        $value = match (true) {
            $model instanceof Setting => $model->key,
            filled($model->getAttribute('number')) && filled($model->getAttribute('subject')) => "{$model->number} {$model->subject}",
            default => collect(['name', 'title', 'subject', 'number', 'email', 'note'])->map(fn ($key) => $model->getAttribute($key))->first(fn ($value) => is_string($value) && $value !== ''),
        };

        return $value === null ? null : Str::limit((string) $value, 250);
    }

    private function telcoOf(?Model $model): ?int
    {
        return match (true) {
            // A company that is gone can't be pointed at.
            $model instanceof Telco => $model->exists ? $model->getKey() : null,
            $model !== null && filled($model->getAttribute('telco_id')) => (int) $model->getAttribute('telco_id'),
            default => Auth::user()?->telco_id,
        };
    }
}

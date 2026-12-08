<?php

namespace App\Models;

use Database\Factories\AiNoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** What the AI said about a ticket, a device or all of a company's devices. Staff only. */
class AiNote extends Model
{
    /** @use HasFactory<AiNoteFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /** After this long, whatever was writing it has died. */
    private const GIVE_UP_MINUTES = 10;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['result' => 'array'];
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function isPending(): bool
    {
        return $this->state === self::PENDING && $this->created_at->gt(now()->subMinutes(self::GIVE_UP_MINUTES));
    }

    public static function latestFor(Model $subject): ?self
    {
        return self::whereMorphedTo('subject', $subject)->latest('id')->first();
    }

    public static function lastAnswerFor(Model $subject): ?self
    {
        return self::whereMorphedTo('subject', $subject)->where('state', self::READY)->latest('id')->first();
    }
}

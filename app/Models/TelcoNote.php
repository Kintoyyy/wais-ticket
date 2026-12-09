<?php

namespace App\Models;

use App\Enums\NoteCategory;
use App\Models\Concerns\BelongsToTelco;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

class TelcoNote extends Model
{
    use BelongsToTelco, HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'category' => NoteCategory::class,
            'is_pinned' => 'boolean',
            'is_shared' => 'boolean',
            'expires_at' => 'datetime',
            'review_on' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('visible', function (Builder $query): void {
            $user = Auth::user();

            if ($user?->telco_id) {
                $query->where('is_shared', true);
            }

            if ($user && ! $user->isSupervisor()) {
                $query->where('category', '!=', NoteCategory::Commercial->value);
            }
        });

        // One at a time, so the files themselves go too.
        static::deleting(fn (TelcoNote $note) => $note->attachments()->get()->each->delete());
    }

    /** Pinned warnings that still apply. */
    public function scopeWarnings(Builder $query): void
    {
        $query->where('is_pinned', true)
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id')->withTrashed();
    }
}

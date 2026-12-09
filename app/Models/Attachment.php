<?php

namespace App\Models;

use App\Services\Tickets\TicketService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class Attachment extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // Follows its message or company note: the files are as private as it is.
        static::addGlobalScope('telco', function (Builder $query): void {
            if (Auth::user()?->telco_id) {
                $query->where(fn (Builder $query) => $query
                    ->where(fn (Builder $q) => $q->whereHas('ticket')->where(fn (Builder $q) => $q->whereNull('ticket_message_id')->orWhereHas('message')))
                    ->orWhereHas('note'));
            }
        });

        static::deleted(fn (Attachment $file) => DB::afterCommit(function () use ($file): void {
            if (! static::withoutGlobalScopes()->where('path', $file->path)->exists()) {
                Storage::disk(TicketService::ATTACHMENT_DISK)->delete($file->path);
            }
        }));
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime_type, 'image/');
    }

    /** How the preview window shows it. */
    public function previewKind(): string
    {
        return match (true) {
            $this->isImage() => 'image',
            str_starts_with($this->mime_type, 'text/') => 'text',
            $this->mime_type === 'application/pdf' => 'pdf',
            $this->mime_type === 'video/mp4' => 'video',
            default => 'other',
        };
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(TicketMessage::class, 'ticket_message_id');
    }

    public function note(): BelongsTo
    {
        return $this->belongsTo(TelcoNote::class, 'telco_note_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}

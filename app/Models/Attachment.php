<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

class Attachment extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // Follows its message: files on an internal note are as private as the note.
        static::addGlobalScope('telco', function (Builder $query): void {
            if (Auth::user()?->telco_id) {
                $query->whereHas('ticket')->where(
                    fn (Builder $q) => $q->whereNull('ticket_message_id')->orWhereHas('message'),
                );
            }
        });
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}

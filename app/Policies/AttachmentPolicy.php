<?php

namespace App\Policies;

use App\Models\Attachment;
use App\Models\TelcoNote;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;

class AttachmentPolicy
{
    /** Checked against unscoped rows so it holds even if a query forgets the telco scope. */
    public function view(User $user, Attachment $attachment): bool
    {
        if (! $user->is_active || $user->temporary_password_until || ! $user->hasVerifiedEmail()) {
            return false;
        }

        if ($attachment->telco_note_id) {
            $note = TelcoNote::withoutGlobalScopes()->find($attachment->telco_note_id);

            return $note !== null && $user->can('view', $note);
        }

        if ($user->isStaff()) {
            return true;
        }

        $ticket = Ticket::withoutGlobalScopes()->find($attachment->ticket_id);
        $message = $attachment->ticket_message_id
            ? TicketMessage::withoutGlobalScopes()->find($attachment->ticket_message_id)
            : null;

        return $user->isTelcoUser()
            && $ticket?->telco_id === $user->telco_id
            && ($attachment->ticket_message_id === null || $message?->is_internal === false);
    }
}

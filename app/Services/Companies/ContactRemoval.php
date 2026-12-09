<?php

namespace App\Services\Companies;

use App\Models\TelcoContact;
use App\Models\User;
use App\Notifications\StaffAlert;
use App\Services\Support\OnCall;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** A company's manager asks us to delete a contact they added. We decide, so nobody we rely on disappears. */
class ContactRemoval
{
    public function __construct(private OnCall $onCall) {}

    public function ask(TelcoContact $contact, ?string $reason, User $actor): void
    {
        $this->authorize('askToDelete', $contact, $actor);

        DB::transaction(function () use ($contact, $reason, $actor): void {
            $contact->update(['delete_asked_at' => now(), 'delete_asked_by_id' => $actor->id, 'delete_reason' => $reason]);

            Notification::send($this->onCall->supervisors(), new StaffAlert(
                'A company wants a contact deleted',
                "{$contact->telco->name}: {$actor->name} asked us to delete {$contact->name}. {$reason}",
                url("/admin/companies/{$contact->telco_id}"),
            ));
        });
    }

    public function keep(TelcoContact $contact, User $actor): void
    {
        $this->authorize('delete', $contact, $actor);
        $asker = $contact->deleteAskedBy;

        DB::transaction(function () use ($contact, $asker): void {
            $contact->update(['delete_asked_at' => null, 'delete_asked_by_id' => null, 'delete_reason' => null]);
            $this->tell($asker, "We kept {$contact->name} as a contact");
        });
    }

    public function delete(TelcoContact $contact, User $actor): bool
    {
        $this->authorize('delete', $contact, $actor);
        $asker = $contact->deleteAskedBy;

        return DB::transaction(function () use ($contact, $asker): bool {
            $this->tell($asker, "We deleted {$contact->name} from your contacts");

            return (bool) $contact->delete();
        });
    }

    private function tell(?User $asker, string $title): void
    {
        if ($asker?->is_active) {
            $asker->notifyNow(PanelNotification::make()->title(e($title))->info()->toDatabase());
        }
    }

    private function authorize(string $ability, TelcoContact $contact, User $actor): void
    {
        if ($actor->cannot($ability, $contact)) {
            throw new AuthorizationException;
        }
    }
}

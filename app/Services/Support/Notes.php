<?php

namespace App\Services\Support;

use App\Models\Attachment;
use App\Models\TelcoNote;
use App\Models\User;
use App\Services\Tickets\TicketService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class Notes
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $files  stored path => original name. Files it already has that aren't listed are removed.
     */
    public function save(TelcoNote $note, array $data, array $files, User $actor): TelcoNote
    {
        Gate::forUser($actor)->authorize($note->exists ? 'update' : 'create', $note->exists ? $note : TelcoNote::class);

        return DB::transaction(function () use ($note, $data, $files, $actor): TelcoNote {
            $note->fill($data)->save();
            $has = $note->attachments()->get();
            $has->whereNotIn('path', array_keys($files))->each->delete();

            foreach (array_diff_key($files, $has->keyBy('path')->all()) as $path => $name) {
                // Taking another ticket's file would show it to people who may not see it.
                if (Attachment::withoutGlobalScopes()->where('path', $path)->exists()) {
                    throw ValidationException::withMessages(['attachments' => "{$name} is already used somewhere else. Upload it again."]);
                }

                $note->attachments()->create(['user_id' => $actor->id, ...TicketService::fileDetails($path, $name)]);
            }

            return $note;
        });
    }
}

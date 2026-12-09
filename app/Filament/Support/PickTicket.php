<?php

namespace App\Filament\Support;

use App\Models\Ticket;
use Filament\Forms\Components\Select;

class PickTicket
{
    public static function field(): Select
    {
        return Select::make('ticket_id')->label('Ticket')->required()->searchable()
            ->getSearchResultsUsing(fn (string $search) => Ticket::active()->where(fn ($q) => $q->where('number', 'like', "%{$search}%")->orWhere('subject', 'like', "%{$search}%"))->with('telco')->limit(20)->get()->mapWithKeys(fn (Ticket $t) => [$t->id => "{$t->number} · {$t->telco->name} · {$t->subject}"])->all())
            ->getOptionLabelUsing(fn ($value) => Ticket::find($value)?->number);
    }
}

<?php

namespace App\Filament\Portal\Pages;

use App\Models\TelcoNote;
use Filament\Pages\Page;

class SharedNotes extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'Notes';

    protected static ?string $title = 'Notes for your team';

    protected static ?string $slug = 'notes';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.shared-notes';

    protected function getViewData(): array
    {
        return ['notes' => TelcoNote::where('is_shared', true)->with('attachments')->orderBy('title')->get()];
    }
}

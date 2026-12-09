<?php

use App\Enums\NoteCategory;
use App\Enums\Role;
use App\Filament\Admin\Resources\TelcoResource\Pages\ViewTelco;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\NotesRelationManager;
use App\Livewire\TicketConversation;
use App\Models\Attachment;
use App\Models\Telco;
use App\Models\TelcoNote;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Support\Notes;
use App\Services\Tickets\TicketService;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['app.require_staff_mfa' => false]);
    $this->disk = Storage::fake(TicketService::ATTACHMENT_DISK);
    $this->telco = Telco::factory()->create();
    $this->agent = User::factory()->role(Role::Agent)->create();
    $this->supervisor = User::factory()->role(Role::Supervisor)->create();
    $this->customer = User::factory()->forTelco($this->telco)->create();
    $this->outsider = User::factory()->forTelco(Telco::factory()->create())->create();
    $this->stored = function (string $name = 'a.txt'): string {
        $this->disk->put($path = TicketService::ATTACHMENT_DIR."/{$name}", 'plain text');

        return $path;
    };
    $this->note = function (bool $shared = true, NoteCategory $category = NoteCategory::Procedure): TelcoNote {
        $note = new TelcoNote(['telco_id' => $this->telco->id]);

        return app(Notes::class)->save($note, ['title' => 'Map', 'body' => 'See file', 'category' => $category, 'is_shared' => $shared], [($this->stored)(fake()->uuid().'.txt') => 'map.txt'], $this->supervisor);
    };
    Filament::setCurrentPanel('admin');
});

it('adds, keeps and removes files on a note', function () {
    $this->actingAs($this->agent);
    $notes = fn () => livewire(NotesRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class]);

    $notes()->callAction(TestAction::make(CreateAction::class)->table(), ['title' => 'Map', 'category' => NoteCategory::Procedure->value, 'body' => 'See file', 'attachments' => [UploadedFile::fake()->createWithContent('map.txt', 'plain text')]])->assertHasNoFormErrors();
    $file = Attachment::sole();
    expect($file)->name->toBe('map.txt')->user_id->toBe($this->agent->id)->and($file->note)->owner_id->toBe($this->agent->id)->telco_id->toBe($this->telco->id);

    $notes()->callAction(TestAction::make(EditAction::class)->table($file->note), ['title' => 'New title'])->assertHasNoFormErrors();
    expect($file->fresh())->not->toBeNull()->and($file->note->fresh()->title)->toBe('New title');

    $notes()->callAction(TestAction::make(EditAction::class)->table($file->note), ['attachments' => []])->assertHasNoFormErrors();
    expect(Attachment::count())->toBe(0);
    $this->disk->assertMissing($file->path);
});

it('removes the files with the note', function () {
    $note = ($this->note)();
    $path = $note->attachments()->sole()->path;
    $note->delete();

    expect(Attachment::count())->toBe(0);
    $this->disk->assertMissing($path);
});

it('shows a shared note\'s files only to that company', function () {
    $file = ($this->note)()->attachments()->sole();

    $this->actingAs($this->customer)->get(route('attachments.show', $file))->assertOk();
    $this->get('/portal/notes')->assertOk()->assertSee('map.txt');
    $this->actingAs($this->outsider)->get(route('attachments.show', $file))->assertNotFound();
    $this->get('/portal/notes')->assertDontSee('map.txt');
    expect($this->outsider->can('view', $file))->toBeFalse();
});

it('keeps other notes\' files from companies, and commercial ones from agents', function () {
    $internal = ($this->note)(shared: false)->attachments()->sole();
    $commercial = ($this->note)(category: NoteCategory::Commercial)->attachments()->sole();

    $this->actingAs($this->customer)->get(route('attachments.show', $internal))->assertNotFound();
    $this->get(route('attachments.show', $commercial))->assertNotFound();
    expect($this->customer->can('view', $internal))->toBeFalse();

    $this->actingAs($this->agent)->get(route('attachments.show', $internal))->assertOk();
    $this->get(route('attachments.show', $commercial))->assertForbidden();
    $this->actingAs($this->supervisor)->get(route('attachments.show', $commercial))->assertOk();
});

it('cannot take a file from somewhere else', function () {
    $theirs = ($this->note)(shared: false)->attachments()->sole();

    app(Notes::class)->save(new TelcoNote(['telco_id' => $this->telco->id]), ['title' => 'x', 'body' => 'x', 'category' => NoteCategory::Quirk], [$theirs->path => 'x'], $this->agent);
})->throws(ValidationException::class);

it('never gives out or attaches a private file by its path', function () {
    $secret = ($this->stored)('secret.txt');
    $ticket = Ticket::factory()->for($this->telco)->create();
    Filament::setCurrentPanel('portal');
    $this->actingAs($this->customer);

    $chat = livewire(TicketConversation::class, ['record' => $ticket])->set('data.attachments', ['x' => $secret]);
    $urls = $chat->instance()->form->getComponent('attachments')->getUploadedFiles();
    $chat->call('send');

    expect($urls)->toBe(['x' => null])->and(Attachment::count())->toBe(0);
});

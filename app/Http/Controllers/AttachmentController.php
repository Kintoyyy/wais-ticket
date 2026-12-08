<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Services\Tickets\TicketService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttachmentController
{
    public function __invoke(Attachment $attachment): StreamedResponse
    {
        Gate::authorize('view', $attachment);

        $disk = Storage::disk(TicketService::ATTACHMENT_DISK);
        abort_unless($disk->exists($attachment->path), 404);

        return $disk->response($attachment->path, $attachment->name, [
            'Content-Type' => $attachment->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=3600',
        ], $attachment->isImage() ? 'inline' : 'attachment');
    }
}

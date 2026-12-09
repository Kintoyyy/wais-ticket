<?php

namespace App\Http\Controllers;

use App\Filament\Admin\Pages\Inbox;
use App\Services\Mail\InboxException;
use App\Services\Mail\ResendInbox;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A file in an email. */
class InboxFileController
{
    /** The only ones a browser may open by itself. */
    private const IMAGES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'];

    public function __invoke(ResendInbox $inbox, string $email, string $file): StreamedResponse
    {
        $user = auth()->user();
        abort_unless(Inbox::canAccess() && $user->is_active && ! $user->temporary_password_until && $user->hasVerifiedEmail(), 403);

        try {
            $found = $inbox->file($email, $file);
        } catch (InboxException) {
            abort(404);
        }

        $response = Http::withOptions(['stream' => true])->connectTimeout(5)->timeout(120)->get($found['url']);
        abort_if($response->failed(), 404);
        $body = $response->toPsrResponse()->getBody();

        $name = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\%]+/', ' ', mb_scrub($found['name']))) ?: 'attachment';
        $type = self::IMAGES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;

        return response()->stream(function () use ($body): void {
            while (! $body->eof()) {
                echo $body->read(65536);
            }
        }, 200, [
            'Content-Type' => $type ?? 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition($type ? 'inline' : 'attachment', $name, Str::ascii($name) ?: 'attachment'),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}

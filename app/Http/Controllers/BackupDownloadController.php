<?php

namespace App\Http\Controllers;

use App\Services\Audit\Audit;
use App\Services\Backup\BackupException;
use App\Services\Backup\Backups;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Sends a whole backup to an admin. */
class BackupDownloadController extends Controller
{
    public function __invoke(Request $request, Backups $backups, string $name): BinaryFileResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);

        try {
            $path = $backups->path($name);
        } catch (BackupException) {
            abort(404);
        }

        app(Audit::class)->record('downloaded a backup', label: $name);

        return response()->download($path, $name, ['Content-Type' => 'application/zip']);
    }
}

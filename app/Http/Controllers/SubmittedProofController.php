<?php

namespace App\Http\Controllers;

use App\Models\PaymentSubmission;
use App\Models\Transaction;
use App\Services\Billing\Ledger;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The proof a company sent from the portal, for our admins and that company's managers. */
class SubmittedProofController
{
    public function __invoke(PaymentSubmission $submission): StreamedResponse
    {
        $user = auth()->user();
        abort_unless($user->can('viewAny', Transaction::class) || ($user->isTelcoManager() && $user->telco_id === $submission->telco_id && $user->canUseApp() && $user->telco?->show_billing), 403);

        $disk = Storage::disk(Ledger::PROOF_DISK);
        abort_unless($disk->exists($submission->proof_path), 404);
        $isImage = str_starts_with((string) $disk->mimeType($submission->proof_path), 'image/');

        return $disk->response($submission->proof_path, "proof-{$submission->id}.".pathinfo($submission->proof_path, PATHINFO_EXTENSION), [
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ], $isImage ? 'inline' : 'attachment');
    }
}

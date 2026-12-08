<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Services\Billing\Ledger;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentProofController
{
    public function __invoke(Transaction $transaction): StreamedResponse
    {
        Gate::authorize('view', $transaction);

        $disk = Storage::disk(Ledger::PROOF_DISK);
        abort_unless($transaction->proof_path && $disk->exists($transaction->proof_path), 404);
        $isImage = str_starts_with((string) $disk->mimeType($transaction->proof_path), 'image/');

        return $disk->response($transaction->proof_path, "payment-{$transaction->id}.".pathinfo($transaction->proof_path, PATHINFO_EXTENSION), [
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ], $isImage ? 'inline' : 'attachment');
    }
}

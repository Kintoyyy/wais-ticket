<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Services\Billing\Bills;
use Illuminate\Http\Response;

/** A payment's receipt as a PDF, for our admins and for the company's managers. */
class ReceiptController
{
    public function __invoke(Transaction $transaction, Bills $bills): Response
    {
        $user = auth()->user();
        abort_unless($user->can('viewAny', Transaction::class) || ($user->isTelcoManager() && $user->telco_id === $transaction->telco_id && $user->canUseApp() && $user->telco?->show_billing), 403);

        return $bills->receipt($transaction)->stream(Bills::receiptFileName($transaction));
    }
}

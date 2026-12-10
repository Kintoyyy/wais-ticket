<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Filament\Admin\Pages\Payments;
use App\Models\Retainer;
use App\Models\User;
use App\Notifications\StaffAlert;
use App\Services\Billing\Bills;
use App\Services\Billing\Ledger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;
use Throwable;

class CheckPayments extends Command
{
    protected $signature = 'payments:check';

    protected $description = 'Add retainer charges, email companies their bills, and remind admins about unpaid ones';

    public function handle(Ledger $ledger, Bills $bills): int
    {
        $failed = 0;

        foreach (Retainer::whereHas('telco', fn ($query) => $query->where('is_active', true))->get() as $retainer) {
            try {
                $ledger->addCharges($retainer);
            } catch (Throwable $e) {
                // One company's problem must not stop the others being charged.
                report($e);
                $failed++;
            }
        }

        // Bills for companies, by email.
        try {
            $bills->sendDue();
        } catch (Throwable $e) {
            report($e);
            $failed++;
        }

        $admins = User::whereNull('telco_id')->where('is_active', true)->where('role', Role::Admin)->get();
        $chase = $ledger->toChase();

        if (config('support.payment_reminders') && $chase->isNotEmpty() && $admins->isNotEmpty()) {
            $lines = $chase->map(fn (array $row) => "{$row['telco']->name}: ".Ledger::pesos($row['amount']).', due '.$row['charges']->min('due_on')->format('M j'));
            Notification::send($admins, new StaffAlert('Payments to follow up', $lines->implode("\n"), Payments::getUrl(panel: 'admin')));
            $chase->each(fn (array $row) => $row['charges']->each->update(['reminded_on' => Ledger::today()]));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

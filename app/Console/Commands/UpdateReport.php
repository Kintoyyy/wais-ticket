<?php

namespace App\Console\Commands;

use App\Filament\Admin\Pages\SystemCheck;
use App\Notifications\StaffAlert;
use App\Services\Support\OnCall;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/** The deploy script runs this, so System check can show how it went. */
class UpdateReport extends Command
{
    protected $signature = 'updates:report {result : done or failed} {version?}';

    protected $description = 'Record whether the newest version was installed';

    public function handle(OnCall $onCall): int
    {
        $worked = $this->argument('result') === 'done';
        Cache::forever('update.last', ['worked' => $worked, 'version' => $this->argument('version'), 'at' => now()->timestamp]);

        if (! $worked) {
            Notification::send($onCall->supervisors(), new StaffAlert('The newest version could not be installed', 'Open the server and run deploy.sh to see why.', SystemCheck::getUrl(panel: 'admin'), urgent: true));
        }

        return self::SUCCESS;
    }
}

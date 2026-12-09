<?php

namespace App\Console\Commands;

use App\Services\Pager\Pager;
use Illuminate\Console\Command;

class RingPhones extends Command
{
    protected $signature = 'tickets:ring';

    protected $description = 'Ring the on-call phones about urgent tickets nobody has acknowledged';

    public function handle(Pager $pager): int
    {
        $pager->checkAll();

        return self::SUCCESS;
    }
}

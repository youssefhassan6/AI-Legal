<?php

namespace App\Console\Commands;

use App\Services\InboxPoller;
use App\Services\SimulationEngine;
use Illuminate\Console\Command;

class SimTick extends Command
{
    protected $signature = 'sim:tick';
    protected $description = 'دورة المحاكاة: سحب الردود الواردة ثم إرسال البريد المستحق';

    public function handle(InboxPoller $poller, SimulationEngine $engine): int
    {
        $polled = $poller->poll();
        $sent = $engine->dispatchDue();

        $this->info("polled: {$polled}, sent: {$sent}");

        return self::SUCCESS;
    }
}

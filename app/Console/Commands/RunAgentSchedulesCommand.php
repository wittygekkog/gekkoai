<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Agents\AgentScheduleRunner;
use Illuminate\Console\Command;

/**
 * Dispatches due agent schedules. Safe under multiple workers via unique run locks.
 */
class RunAgentSchedulesCommand extends Command
{
    protected $signature = 'agents:run-schedules';

    protected $description = 'Dispatch due agent schedules (inactive schedules are skipped)';

    public function handle(AgentScheduleRunner $runner): int
    {
        if (getSetting('agent-schedules-enabled', '0') !== '1') {
            $this->info('Agent schedules are disabled (agent-schedules-enabled=0).');

            return self::SUCCESS;
        }

        $count = $runner->dispatchDue();
        $this->info('Dispatched '.$count.' schedule run(s).');

        return self::SUCCESS;
    }
}

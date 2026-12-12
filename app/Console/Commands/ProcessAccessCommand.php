<?php

namespace App\Console\Commands;

use App\Access\ScheduledTasks;
use Illuminate\Console\Command;

final class ProcessAccessCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'access:process';

    /**
     * @var string
     */
    protected $description = 'Close expired access, retry failed removals and send due reminders';

    public function handle(ScheduledTasks $tasks): int
    {
        $tasks->run();

        return self::SUCCESS;
    }
}

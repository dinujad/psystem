<?php

namespace App\Console\Commands;

use App\Services\WorkReminders;
use Illuminate\Console\Command;

class WorkRemindersCommand extends Command
{
    protected $signature = 'work:reminders';

    protected $description = 'Prepares the to-dos of the week and sends WhatsApp reminders for to-dos and stuck production jobs';

    public function handle(WorkReminders $reminders): int
    {
        $reminders->run();

        return 0;
    }
}

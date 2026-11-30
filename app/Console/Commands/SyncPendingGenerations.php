<?php

namespace App\Console\Commands;

use App\Services\Pixelforge\PendingSync;
use Illuminate\Console\Command;

class SyncPendingGenerations extends Command
{
    protected $signature = 'pixelforge:sync {--older-than=60 : seconds since the last change}';

    protected $description = 'Poll Pixelforge for generations still waiting on a webhook';

    public function handle(PendingSync $sync): int
    {
        $this->line('checked '.$sync->run(olderThanSeconds: (int) $this->option('older-than')).' generation(s)');

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Services\Pixelforge\GenerationUpdater;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Console\Command;

/**
 * Safety net for missed webhooks (delivery isn't guaranteed): poll generations that haven't
 * changed for a while. Also re-queues submissions whose job was lost.
 */
class SyncPendingGenerations extends Command
{
    protected $signature = 'pixelforge:sync {--older-than=60 : seconds since the last change}';

    protected $description = 'Poll Pixelforge for generations still waiting on a webhook';

    public function handle(PixelforgeClient $client, GenerationUpdater $updater): int
    {
        $cutoff = now()->subSeconds((int) $this->option('older-than'));

        Generation::whereIn('status', [Generation::QUEUED, Generation::PROCESSING])
            ->whereNotNull('pixelforge_id')
            ->where('updated_at', '<', $cutoff)
            ->limit(50)
            ->each(function (Generation $generation) use ($client, $updater) {
                $response = $client->getGeneration($generation->pixelforge_id);
                if ($response->successful()) {
                    $updater->apply($generation, $response->json());
                    $this->line("synced {$generation->uuid} -> {$response->json('status')}");
                }
            });

        Generation::where('status', Generation::SUBMITTING)
            ->where('updated_at', '<', now()->subMinutes(5))
            ->each(fn (Generation $g) => SubmitGeneration::dispatch($g->id));

        return self::SUCCESS;
    }
}

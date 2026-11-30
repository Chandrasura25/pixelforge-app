<?php

namespace App\Services\Pixelforge;

use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use Illuminate\Database\Eloquent\Builder;

/**
 * Safety net for missed webhooks (Pixelforge's delivery isn't guaranteed): poll generations that
 * haven't changed for a while, and re-queue submissions whose job was lost. Runs from the
 * pixelforge:sync command and, throttled, when a user opens their history, so it works even on a
 * host that sleeps when idle.
 */
class PendingSync
{
    public function __construct(
        private readonly PixelforgeClient $client,
        private readonly GenerationUpdater $updater,
    ) {}

    /** @return int how many generations were checked */
    public function run(?int $userId = null, int $olderThanSeconds = 60, int $limit = 50): int
    {
        $scope = fn (Builder $q) => $userId ? $q->where('user_id', $userId) : $q;
        $checked = 0;

        Generation::whereIn('status', [Generation::QUEUED, Generation::PROCESSING])
            ->whereNotNull('pixelforge_id')
            ->where('updated_at', '<', now()->subSeconds($olderThanSeconds))
            ->tap($scope)
            ->limit($limit)
            ->get()
            ->each(function (Generation $generation) use (&$checked) {
                $checked++;
                $response = $this->client->getGeneration($generation->pixelforge_id);
                if ($response->successful()) {
                    $this->updater->apply($generation, $response->json());
                }
            });

        Generation::where('status', Generation::SUBMITTING)
            ->where('updated_at', '<', now()->subMinutes(2))
            ->tap($scope)
            ->limit($limit)
            ->get()
            ->each(function (Generation $generation) {
                $generation->touch(); // don't re-queue it again on the next pass
                SubmitGeneration::dispatch($generation->id);
            });

        return $checked;
    }
}

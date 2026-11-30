<?php

namespace App\Services\Pixelforge;

use App\Models\Generation;
use App\Services\Ledger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The single place that moves a generation to a new state, from a webhook, a POST response or a
 * poll. Whatever order those arrive in, the result is the same:
 *  - the row is locked while it changes, so two deliveries can't race each other;
 *  - status only moves forward (a late "processing" never undoes "succeeded");
 *  - the cost is computed and the user charged exactly once, when it first becomes succeeded.
 */
class GenerationUpdater
{
    public function __construct(
        private readonly CostCalculator $costs,
        private readonly Ledger $ledger,
    ) {}

    /** Find our row for a Pixelforge generation object (by its id, or by our uuid in metadata). */
    public function find(array $remote): ?Generation
    {
        return Generation::where('pixelforge_id', $remote['id'] ?? '')->first()
            ?? Generation::where('uuid', $remote['metadata']['local_id'] ?? '')->first();
    }

    public function apply(Generation $generation, array $remote): Generation
    {
        return DB::transaction(function () use ($generation, $remote) {
            /** @var Generation $g */
            $g = Generation::whereKey($generation->getKey())->lockForUpdate()->firstOrFail();

            $g->pixelforge_id ??= $remote['id'] ?? null;
            $g->provider_created_at ??= isset($remote['created_at']) ? Carbon::parse($remote['created_at']) : null;
            $g->rates ??= $remote['rates'] ?? null;

            $new = $remote['status'] ?? null;
            $moves = isset(Generation::ORDER[$new]) && Generation::ORDER[$new] > Generation::ORDER[$g->status];

            if ($moves) {
                $g->status = $new;

                if ($new === Generation::SUCCEEDED) {
                    $g->usage = $remote['usage'];
                    $g->rates = $remote['rates'];
                    $g->provider_cost_nanos = $this->costs->providerCost($remote['usage'], $remote['rates']);
                    $g->charge_nanos = $this->costs->charge($g->provider_cost_nanos);
                }
                if ($new === Generation::FAILED) {
                    $g->error_code = $remote['error']['code'] ?? 'failed';
                    $g->error_message = $remote['error']['message'] ?? 'The generation failed. You were not charged.';
                }
                if (in_array($new, [Generation::SUCCEEDED, Generation::FAILED], true)) {
                    $g->provider_completed_at = isset($remote['completed_at']) ? Carbon::parse($remote['completed_at']) : now();
                }
            }

            // A newer signed image URL can come with any later read of a succeeded generation.
            if ($g->status === Generation::SUCCEEDED && ! empty($remote['image_url'])) {
                $g->image_url = $remote['image_url'];
                $g->image_url_expires_at = isset($remote['image_url_expires_at']) ? Carbon::parse($remote['image_url_expires_at']) : null;
            }

            $g->save();

            if ($g->isFinal()) {
                $this->ledger->settle($g);
            }

            return $g;
        });
    }

    /** Our own failure before Pixelforge accepted it (rejected, or gave up retrying). Never billed. */
    public function failLocally(Generation $generation, string $code, string $message): Generation
    {
        return DB::transaction(function () use ($generation, $code, $message) {
            $g = Generation::whereKey($generation->getKey())->lockForUpdate()->firstOrFail();
            if ($g->isFinal() || $g->pixelforge_id) {
                return $g; // Pixelforge has it (or it already finished): its events decide.
            }
            $g->forceFill(['status' => Generation::FAILED, 'error_code' => $code, 'error_message' => $message])->save();
            $this->ledger->settle($g);

            return $g;
        });
    }
}

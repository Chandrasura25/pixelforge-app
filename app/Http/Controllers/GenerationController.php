<?php

namespace App\Http\Controllers;

use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Services\Ledger;
use App\Services\Pixelforge\CostCalculator;
use App\Services\Pixelforge\PixelforgeClient;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController
{
    public const SIZES = ['1024x1024', '1536x1024', '1024x1536'];
    public const QUALITIES = ['low', 'medium', 'high'];

    public function index(Request $request, PixelforgeClient $client, \App\Services\Pixelforge\PendingSync $sync): Response
    {
        // Missed-webhook safety net, at most every 15s per user (the page polls every 2s while busy).
        if (\Illuminate\Support\Facades\Cache::add('pending-sync:'.$request->user()->id, true, 15)) {
            $sync->run(userId: $request->user()->id, olderThanSeconds: 45, limit: 5);
        }

        $generations = $request->user()->generations()->latest('id')->limit(50)->get();

        return Inertia::render('Generations', [
            'pricing' => $client->pricing(),
            'markupBps' => (int) config('services.pixelforge.markup_bps'),
            'sizes' => self::SIZES,
            'qualities' => self::QUALITIES,
            'generations' => $generations->map->toFrontend(),
        ]);
    }

    public function store(Request $request, PixelforgeClient $client, CostCalculator $costs, Ledger $ledger): RedirectResponse
    {
        $data = $request->validate([
            'prompt' => ['required', 'string', 'max:4000'],
            'size' => ['required', Rule::in(self::SIZES)],
            'quality' => ['required', Rule::in(self::QUALITIES)],
            'reference_images' => ['array', 'max:4'],
            'reference_images.*' => ['url:http,https', 'max:2048'],
        ]);
        $references = array_values(array_filter($data['reference_images'] ?? []));

        // Priced from the current published rates; Pixelforge fixes the real rates at creation.
        $estimate = $costs->estimate($client->pricing(), $data['prompt'], $data['size'], $data['quality'], count($references));

        /** @var User $user */
        $user = $request->user();

        $generation = DB::transaction(function () use ($user, $data, $references, $estimate, $ledger) {
            // Lock the user so two tabs can't both spend the same credit.
            User::whereKey($user->id)->lockForUpdate()->first();

            if ($ledger->balance($user) < $estimate['max']) {
                return null;
            }

            $generation = Generation::create([
                'uuid' => (string) Str::uuid(),
                'user_id' => $user->id,
                'prompt' => $data['prompt'],
                'size' => $data['size'],
                'quality' => $data['quality'],
                'reference_images' => $references,
                'estimated_min_charge_nanos' => $estimate['min'],
                'estimated_max_charge_nanos' => $estimate['max'],
            ]);
            $ledger->hold($generation);

            return $generation;
        });

        if (! $generation) {
            return back()->with('error', 'Not enough credits: this image can cost up to '.Money::format($estimate['max']).'. Buy credits to continue.');
        }

        SubmitGeneration::dispatch($generation->id)->afterCommit();

        return to_route('generations.index');
    }

    /** Refreshes one generation from Pixelforge (e.g. to get a fresh image URL). */
    public function refresh(Request $request, string $uuid, PixelforgeClient $client, \App\Services\Pixelforge\GenerationUpdater $updater): RedirectResponse
    {
        $generation = $request->user()->generations()->where('uuid', $uuid)->firstOrFail();
        if ($generation->pixelforge_id) {
            $response = $client->getGeneration($generation->pixelforge_id);
            if ($response->successful()) {
                $updater->apply($generation, $response->json());
            }
        }

        return back();
    }
}

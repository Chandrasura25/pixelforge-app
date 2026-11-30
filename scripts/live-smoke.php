<?php

// Live smoke test against the real Pixelforge API (uses PIXELFORGE_API_KEY from .env).
// Run: php scripts/live-smoke.php "[succeed] a red kite over the sea"

use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Services\Ledger;
use App\Services\Pixelforge\CostCalculator;
use App\Services\Pixelforge\GenerationUpdater;
use App\Services\Pixelforge\PixelforgeClient;
use App\Support\Money;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$prompt = $argv[1] ?? '[succeed] a red kite over the sea';
$client = app(PixelforgeClient::class);
$ledger = app(Ledger::class);

$user = User::firstOrCreate(['email' => 'smoke@local.test'], ['name' => 'Smoke Test', 'password' => bcrypt(Str::random(32))]);
if ($ledger->balance($user) < Money::NANOS_PER_DOLLAR) {
    $ledger->purchase($user, Money::NANOS_PER_DOLLAR);
}

$estimate = app(CostCalculator::class)->estimate($client->pricing(), $prompt, '1024x1024', 'low', 0);
$g = Generation::create([
    'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'prompt' => $prompt, 'size' => '1024x1024', 'quality' => 'low',
    'reference_images' => [], 'estimated_min_charge_nanos' => $estimate['min'], 'estimated_max_charge_nanos' => $estimate['max'],
]);
$ledger->hold($g);
echo "estimate ".Money::format($estimate['min']).' - '.Money::format($estimate['max'])."\n";

SubmitGeneration::dispatchSync($g->id);
$g->refresh();
echo "submitted: {$g->status} {$g->pixelforge_id}\n";

for ($i = 0; $i < 40 && $g->pixelforge_id && ! $g->isFinal(); $i++) {
    sleep(3);
    $r = $client->getGeneration($g->pixelforge_id);
    $g = app(GenerationUpdater::class)->apply($g, $r->json());
    echo "  poll {$i}: {$g->status}\n";
}

echo "final: {$g->status}; provider cost ".($g->provider_cost_nanos !== null ? Money::toDecimal($g->provider_cost_nanos) : '-')
    ."; charged ".($g->charge_nanos !== null ? Money::toDecimal($g->charge_nanos) : '-')."; error {$g->error_code}\n";
echo "usage tokens: ".json_encode($g->usage)."\n";
echo "balance now: ".Money::format($ledger->balance($user))."\n";

$today = now('UTC')->toDateString();
$u = $client->usage($today, $today)->json('total');
echo "Pixelforge usage today for this key: ".json_encode($u)."\n";

<?php

namespace App\Http\Controllers;

use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Operator report: per UTC day and per user, what users were charged, what Pixelforge charged us
 * and the profit. A generation counts on the UTC day it completed, the same rule Pixelforge's
 * GET /v1/usage uses, so each day's provider cost can be checked against Pixelforge's own number.
 */
class AdminReportController
{
    public function __invoke(Request $request, PixelforgeClient $client): Response
    {
        abort_unless($request->user()->isAdmin(), 403);

        $end = Carbon::parse($request->query('end', now('UTC')->toDateString()), 'UTC')->startOfDay();
        $start = Carbon::parse($request->query('start', $end->copy()->subDays(13)->toDateString()), 'UTC')->startOfDay();

        $rows = Generation::with('user:id,name,email')
            ->where('status', Generation::SUCCEEDED)
            ->whereBetween('provider_completed_at', [$start, $end->copy()->endOfDay()])
            ->get();

        $byDay = [];
        $byDayUser = [];
        foreach ($rows as $g) {
            $day = $g->provider_completed_at->copy()->setTimezone('UTC')->toDateString();
            foreach ([&$byDay[$day], &$byDayUser[$day.'|'.$g->user_id]] as &$bucket) {
                $bucket ??= ['generations' => 0, 'charged' => 0, 'cost' => 0];
                $bucket['generations']++;
                $bucket['charged'] += $g->charge_nanos;
                $bucket['cost'] += $g->provider_cost_nanos;
            }
            unset($bucket);
            $users[$g->user_id] = $g->user;
        }

        // Pixelforge's own numbers for this key, to reconcile against.
        $usage = [];
        $response = $client->usage($start->toDateString(), $end->toDateString());
        foreach ($response->successful() ? $response->json('data', []) : [] as $day) {
            $usage[$day['date']] = ['generations' => $day['generations'], 'cost' => Money::toNanos($day['cost_usd'])];
        }

        $days = [];
        for ($d = $end->copy(); $d->gte($start); $d->subDay()) {
            $key = $d->toDateString();
            $ours = $byDay[$key] ?? ['generations' => 0, 'charged' => 0, 'cost' => 0];
            $theirs = $usage[$key] ?? null;
            $days[] = [
                'date' => $key,
                'generations' => $ours['generations'],
                'charged' => Money::format($ours['charged']),
                'cost' => Money::toDecimal($ours['cost']),
                'profit' => Money::format($ours['charged'] - $ours['cost']),
                'pixelforge_cost' => $theirs ? Money::toDecimal($theirs['cost']) : null,
                'matches' => $theirs ? ($theirs['cost'] === $ours['cost'] && $theirs['generations'] === $ours['generations']) : null,
            ];
        }

        $perUser = [];
        foreach ($byDayUser as $key => $b) {
            [$day, $userId] = explode('|', $key);
            $perUser[] = [
                'date' => $day,
                'user' => $users[$userId]->name.' <'.$users[$userId]->email.'>',
                'generations' => $b['generations'],
                'charged' => Money::format($b['charged']),
                'cost' => Money::toDecimal($b['cost']),
                'profit' => Money::format($b['charged'] - $b['cost']),
            ];
        }
        usort($perUser, fn ($a, $b) => [$b['date'], $a['user']] <=> [$a['date'], $b['user']]);

        return Inertia::render('AdminReport', [
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'days' => $days,
            'perUser' => $perUser,
            'usageAvailable' => $response->successful(),
        ]);
    }
}

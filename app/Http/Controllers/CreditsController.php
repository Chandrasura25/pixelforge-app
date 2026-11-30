<?php

namespace App\Http\Controllers;

use App\Services\Ledger;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CreditsController
{
    public const PACKS = ['1.00', '5.00', '20.00'];

    /** A pretend purchase: adds credits, no payment. */
    public function store(Request $request, Ledger $ledger): RedirectResponse
    {
        $data = $request->validate(['amount' => ['required', Rule::in(self::PACKS)]]);
        $ledger->purchase($request->user(), Money::toNanos($data['amount']));

        return back();
    }
}

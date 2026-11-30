<?php

namespace App\Services;

use App\Models\CreditEntry;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Credit balances. Every movement is a row; the balance is their sum. Holds, releases and charges
 * are unique per generation at the database level, so replaying an event can never move money twice.
 */
class Ledger
{
    public function balance(User $user): int
    {
        return (int) CreditEntry::where('user_id', $user->id)->sum('amount_nanos');
    }

    public function purchase(User $user, int $nanos): void
    {
        CreditEntry::create(['user_id' => $user->id, 'type' => CreditEntry::PURCHASE, 'amount_nanos' => $nanos]);
    }

    /** Reserve the generation's worst-case price. Call inside the transaction that locks the user. */
    public function hold(Generation $generation): void
    {
        $this->entry($generation, CreditEntry::HOLD, -$generation->estimated_max_charge_nanos);
    }

    /** Give the hold back and, if it succeeded, take the real charge. Safe to call more than once. */
    public function settle(Generation $generation): void
    {
        $this->entry($generation, CreditEntry::RELEASE, $generation->estimated_max_charge_nanos);
        if ($generation->status === Generation::SUCCEEDED && $generation->charge_nanos !== null) {
            $this->entry($generation, CreditEntry::CHARGE, -$generation->charge_nanos);
        }
    }

    private function entry(Generation $generation, string $type, int $amount): void
    {
        // insertOrIgnore + unique(generation_id, type): a second attempt is silently skipped.
        DB::table('credit_entries')->insertOrIgnore([
            'user_id' => $generation->user_id,
            'generation_id' => $generation->id,
            'type' => $type,
            'amount_nanos' => $amount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

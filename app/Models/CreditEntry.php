<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreditEntry extends Model
{
    public const PURCHASE = 'purchase';
    public const HOLD = 'hold';
    public const RELEASE = 'release';
    public const CHARGE = 'charge';

    protected $guarded = [];
}

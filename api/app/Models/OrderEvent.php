<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** @property Carbon $occurred_at */
class OrderEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['order_id', 'type', 'actor', 'note', 'occurred_at'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }
}

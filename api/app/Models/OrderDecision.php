<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderDecision extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['action_id', 'order_id', 'user_id', 'action', 'note'];
}

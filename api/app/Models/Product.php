<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $fillable = ['public_id', 'sku', 'name', 'price_cents', 'stock', 'low_stock_threshold'];

    protected function casts(): array
    {
        return ['price_cents' => 'integer', 'stock' => 'integer', 'low_stock_threshold' => 'integer'];
    }
}

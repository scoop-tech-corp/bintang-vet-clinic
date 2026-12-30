<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockOpnameProduct extends Model
{
    protected $table = 'stock_opname_products';

    protected $guarded = ['id'];

    protected $casts = [
        'quantity'     => 'float',
        'min_quantity' => 'float',
        'isDeleted'    => 'boolean',
    ];
}

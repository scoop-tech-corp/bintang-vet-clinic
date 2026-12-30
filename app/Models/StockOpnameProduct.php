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

    // Jumlah yang harus dibeli agar stok kembali ke batas minimal. null = belum dihitung atau tidak ada batas
    public static function restock(?float $quantity, ?float $minimum): ?float
    {
        if ($quantity === null || $minimum === null) {
            return null;
        }

        return max(0.0, round($minimum - $quantity, 3));
    }
}

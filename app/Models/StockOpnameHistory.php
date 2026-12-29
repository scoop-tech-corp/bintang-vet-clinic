<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockOpnameHistory extends Model
{
    const TYPE_AWAL   = 'awal';
    const TYPE_TAMBAH = 'tambah';
    const TYPE_HITUNG = 'hitung';

    const TYPE_LABELS = [
        self::TYPE_AWAL   => 'Stok awal',
        self::TYPE_TAMBAH => 'Tambah barang',
        self::TYPE_HITUNG => 'Hitung ulang',
    ];

    protected $table = 'stock_opname_histories';

    protected $guarded = ['id'];

    protected $casts = [
        'quantity_before' => 'float',
        'quantity_change' => 'float',
        'quantity_after'  => 'float',
    ];
}

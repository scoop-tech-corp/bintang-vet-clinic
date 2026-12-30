<?php

namespace App\Services;

use App\Models\StockOpnameHistory;
use App\Models\StockOpnameProduct;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Menyusun rekap satu cabang untuk satu bulan dari tabel riwayat, sehingga
 * bulan yang sudah lewat tetap menampilkan stok pada akhir bulan tersebut.
 */
class StockOpnameReport
{
    public static function build(object $branch, Carbon $month): array
    {
        $start = $month->copy()->startOfMonth();
        $next  = $start->copy()->addMonth();

        $everyProduct = StockOpnameProduct::on($branch->connection)
            ->where('branch_id', $branch->id)
            ->where('created_at', '<', $next)
            ->orderBy('id')
            ->get();

        // Produk yang sudah dihapus tidak masuk rekap stok, tetapi riwayatnya tetap dilaporkan
        $products = $everyProduct->filter(function ($product) use ($next) {
            return !$product->isDeleted || $product->deleted_at >= $next->toDateTimeString();
        })->values();

        $ids     = $products->pluck('id')->all();
        $opening = self::lastHistories($branch->connection, $ids, $start);
        $closing = self::lastHistories($branch->connection, $ids, $next);

        $histories = StockOpnameHistory::on($branch->connection)
            ->whereIn('product_id', $everyProduct->pluck('id')->all())
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $next)
            ->orderBy('id')
            ->get();
        $byProduct = $histories->groupBy('product_id');

        $rows = $products->map(function ($product) use ($opening, $closing, $byProduct) {
            $changes = $byProduct->get($product->id, collect());
            $last    = $closing->get($product->id);

            return [
                'product_name' => $product->product_name,
                'unit'         => $product->unit,
                'opening'      => optional($opening->get($product->id))->quantity_after,
                'added'        => round($changes->where('type', '!=', StockOpnameHistory::TYPE_HITUNG)->sum('quantity_change'), 3),
                'adjusted'     => round($changes->where('type', StockOpnameHistory::TYPE_HITUNG)->sum('quantity_change'), 3),
                'closing'      => optional($last)->quantity_after,
                'min_quantity' => $product->min_quantity,
                'restock'      => StockOpnameProduct::restock(optional($last)->quantity_after, $product->min_quantity),
                'note'         => optional($last)->note,
                'updated_at'   => $last ? $last->created_at->format('d/m/Y H:i') : null,
                'updated_by'   => optional($last)->user_name,
            ];
        });

        $names = $everyProduct->mapWithKeys(function ($product) {
            return [$product->id => $product->product_name . ($product->isDeleted ? ' (dihapus)' : '')];
        });

        return [
            'rows'      => $rows,
            'histories' => $histories->map(function ($h) use ($names) {
                return [
                    'date'         => $h->created_at->format('d/m/Y H:i'),
                    'product_name' => $names[$h->product_id],
                    'type'         => StockOpnameHistory::TYPE_LABELS[$h->type],
                    'before'       => $h->quantity_before,
                    'change'       => $h->quantity_change,
                    'after'        => $h->quantity_after,
                    'note'         => $h->note,
                    'user_name'    => $h->user_name,
                ];
            }),
        ];
    }

    // Riwayat terakhir setiap produk sebelum waktu tertentu
    private static function lastHistories(string $connection, array $ids, Carbon $before): Collection
    {
        $lastIds = StockOpnameHistory::on($connection)
            ->whereIn('product_id', $ids)
            ->where('created_at', '<', $before)
            ->groupBy('product_id')
            ->selectRaw('MAX(id) as id')
            ->pluck('id');

        return StockOpnameHistory::on($connection)->whereIn('id', $lastIds)->get()->keyBy('product_id');
    }
}

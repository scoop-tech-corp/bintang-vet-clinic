<?php

namespace App\Exports;

use Carbon\Carbon;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class StockOpnameExport implements WithMultipleSheets
{
    use Exportable;

    private $reports;
    private $month;
    private $withSummary;
    private $unavailable;
    private $usedTitles = [];

    /**
     * @param array $reports     daftar ['branch' => object, 'rows' => Collection, 'histories' => Collection]
     * @param array $unavailable nama subdomain yang datanya tidak bisa diambil
     */
    public function __construct(array $reports, Carbon $month, bool $withSummary = false, array $unavailable = [])
    {
        $this->reports     = $reports;
        $this->month       = $month->copy()->locale('id')->translatedFormat('F Y');
        $this->withSummary = $withSummary;
        $this->unavailable = $unavailable;
    }

    public function sheets(): array
    {
        $this->usedTitles = [];
        $sheets = [];

        if ($this->withSummary) {
            $sheets[] = $this->summarySheet();
        }
        foreach ($this->reports as $report) {
            $sheets[] = $this->branchSheet($report);
        }
        $sheets[] = $this->historySheet();

        return $sheets;
    }

    private function summarySheet(): StockOpnameSheet
    {
        $rows = [];
        foreach ($this->reports as $report) {
            $rows[] = [
                count($rows) + 1,
                $report['branch']->branch_name,
                $report['branch']->source,
                $report['rows']->count(),
                $report['rows']->whereNull('closing')->count(),
                $report['rows']->where('restock', '>', 0)->count(),
                $report['histories']->count(),
            ];
        }
        foreach ($this->unavailable as $source) {
            $rows[] = [count($rows) + 1, 'DATA TIDAK DAPAT DIAMBIL', $source, null, null, null, null];
        }

        return new StockOpnameSheet(
            $this->uniqueTitle('Ringkasan'),
            ['Stock Opname Semua Cabang', "Bulan : {$this->month}"],
            ['No', 'Cabang', 'Subdomain', 'Jumlah Produk', 'Belum Dihitung', 'Produk Perlu Restock', 'Jumlah Perubahan'],
            $rows
        );
    }

    private function branchSheet(array $report): StockOpnameSheet
    {
        $rows = $report['rows']->values()->map(function ($row, $i) {
            return [
                $i + 1,
                $row['product_name'],
                $row['unit'],
                $row['opening'],
                $row['added'],
                $row['adjusted'],
                $row['closing'],
                $row['min_quantity'],
                $row['restock'],
                $row['note'],
                $row['updated_at'],
                $row['updated_by'],
            ];
        })->all();

        return new StockOpnameSheet(
            $this->uniqueTitle($report['branch']->branch_name),
            ['Stock Opname', "Cabang : {$report['branch']->branch_name}", "Bulan : {$this->month}"],
            ['No', 'Produk', 'Satuan', 'Stok Awal Bulan', 'Ditambah', 'Selisih Hitung Ulang', 'Stok Akhir', 'Batas Minimal', 'Perlu Restock', 'Keterangan', 'Terakhir Diubah', 'Diubah Oleh'],
            $rows
        );
    }

    private function historySheet(): StockOpnameSheet
    {
        $rows = [];
        foreach ($this->reports as $report) {
            foreach ($report['histories'] as $h) {
                $rows[] = [
                    $h['date'],
                    $report['branch']->branch_name,
                    $h['product_name'],
                    $h['type'],
                    $h['before'],
                    $h['change'],
                    $h['after'],
                    $h['note'],
                    $h['user_name'],
                ];
            }
        }

        return new StockOpnameSheet(
            $this->uniqueTitle('Riwayat'),
            ['Riwayat Perubahan Stok', "Bulan : {$this->month}"],
            ['Tanggal', 'Cabang', 'Produk', 'Jenis', 'Sebelum', 'Perubahan', 'Sesudah', 'Keterangan', 'Oleh'],
            $rows
        );
    }

    // Excel membatasi nama sheet 31 karakter, tanpa simbol tertentu, dan harus unik
    private function uniqueTitle(string $name): string
    {
        $base  = trim(preg_replace('/[*:\/\\\\?\[\]\']/', ' ', $name));
        $title = Str::substr($base, 0, 31);
        for ($n = 2; in_array(Str::lower($title), $this->usedTitles, true); $n++) {
            $title = Str::substr($base, 0, 27) . " ({$n})";
        }
        $this->usedTitles[] = Str::lower($title);

        return $title;
    }
}

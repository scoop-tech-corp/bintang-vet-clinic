<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Satu sheet berisi baris judul, satu baris kosong, header tabel, lalu isi tabel.
 */
class StockOpnameSheet extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithStrictNullComparison, WithStyles, WithTitle
{
    private $title;
    private $captions;
    private $headings;
    private $rows;

    public function __construct(string $title, array $captions, array $headings, array $rows)
    {
        $this->title    = $title;
        $this->captions = $captions;
        $this->headings = $headings;
        $this->rows     = $rows;
    }

    public function array(): array
    {
        $captions = array_map(function ($caption) {
            return [$caption];
        }, $this->captions);

        return array_merge($captions, [[null]], [$this->headings], $this->rows);
    }

    public function title(): string
    {
        return $this->title;
    }

    // Teks dari user selalu ditulis sebagai teks, supaya tidak terbaca sebagai rumus atau tanggal
    public function bindValue(Cell $cell, $value)
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);
            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function styles(Worksheet $sheet)
    {
        $lastColumn = Coordinate::stringFromColumnIndex(count($this->headings));
        $headingRow = count($this->captions) + 2;
        $lastRow    = $headingRow + count($this->rows);

        // Judul melebar ke kanan agar tidak ikut melebarkan kolom pertama
        foreach (array_keys($this->captions) as $i) {
            $sheet->mergeCells('A' . ($i + 1) . ":{$lastColumn}" . ($i + 1));
        }

        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle("A{$headingRow}:{$lastColumn}{$lastRow}")
            ->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle("A{$headingRow}:{$lastColumn}{$headingRow}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D9EAF7']],
        ]);
        $sheet->freezePane('A' . ($headingRow + 1));

        return [];
    }
}

<?php

namespace App\Exports;

use App\Services\DoctorKpi;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Mengikuti susunan Excel KPI yang dipakai sebelumnya: tiap penilaian berisi
 * jumlah pasien yang mendapat, jumlah pasien, dan persentasenya.
 */
class KpiExport extends DefaultValueBinder implements FromArray, WithColumnWidths, WithCustomValueBinder, WithStrictNullComparison, WithStyles, WithTitle
{
    use Exportable;

    const FIRST_ROW   = 7;
    const FIRST_SCORE = 4;

    private $doctors;
    private $month;
    private $unavailable;

    public function __construct(Collection $doctors, string $month, array $unavailable = [])
    {
        $this->doctors     = $doctors;
        $this->month       = $month;
        $this->unavailable = $unavailable;
    }

    public function title(): string
    {
        return 'KPI Dokter';
    }

    public function array(): array
    {
        $labels = [];
        foreach (DoctorKpi::LABELS as $label) {
            array_push($labels, Str::upper($label), null, null);
        }

        $rows = [
            ['KEY PERFORMANCE INDICATOR'],
            ['POSISI: DOKTER'],
            ['BULAN ' . Str::upper($this->month)],
            [null],
            array_merge(['NO.', 'NAMA DOKTER', 'CABANG', 'KEY PERFORMANCE INDICATOR'], array_fill(0, count($labels) - 1, null), ['TOTAL', 'RANK']),
            array_merge([null, null, null], $labels),
        ];

        foreach ($this->doctors as $i => $doctor) {
            $row = [$i + 1, $doctor['name'], $doctor['branch_name']];
            foreach ($doctor['scores'] as $score) {
                array_push($row, $score['count'], $score['total'], $score['percent']);
            }
            $rows[] = array_merge($row, [$doctor['total'], $doctor['rank']]);
        }

        $min    = DoctorKpi::MIN_PATIENTS;
        $rows[] = [null];
        $rows[] = [null, "Dokter dengan kurang dari {$min} pasien periksa atau kurang dari {$min} pasien sehat belum bisa dinilai."];
        $rows[] = [null, 'Pasien periksa: jasanya mengandung kata "Periksa", selain "Free Periksa". Preventif memakai pasien sehat (grooming, pet hotel, vaksin, cek up).'];
        if ($this->unavailable) {
            $rows[] = [null, 'DATA TIDAK DAPAT DIAMBIL DARI: ' . implode(', ', $this->unavailable)];
        }

        return $rows;
    }

    // Nama dari user selalu ditulis sebagai teks, supaya tidak terbaca sebagai rumus
    public function bindValue(Cell $cell, $value)
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);
            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function columnWidths(): array
    {
        $widths = ['A' => 6, 'B' => 32, 'C' => 30];
        for ($i = self::FIRST_SCORE; $i < $this->totalColumn(); $i++) {
            $widths[Coordinate::stringFromColumnIndex($i)] = 9;
        }

        return $widths + [$this->column($this->totalColumn()) => 10, $this->column($this->totalColumn() + 1) => 8];
    }

    public function styles(Worksheet $sheet)
    {
        $total   = $this->totalColumn();
        $last    = $this->column($total + 1);
        $lastRow = self::FIRST_ROW + max($this->doctors->count(), 1) - 1;

        foreach (['A5:A6', 'B5:B6', 'C5:C6', "{$this->column($total)}5:{$this->column($total)}6", "{$last}5:{$last}6"] as $range) {
            $sheet->mergeCells($range);
        }
        $sheet->mergeCells("D5:{$this->column($total - 1)}5");
        for ($i = self::FIRST_SCORE; $i < $total; $i += 3) {
            $sheet->mergeCells("{$this->column($i)}6:{$this->column($i + 2)}6");
            $percent = $this->column($i + 2);
            $sheet->getStyle("{$percent}" . self::FIRST_ROW . ":{$percent}{$lastRow}")->getNumberFormat()->setFormatCode('0%');
        }
        $sheet->getStyle("{$this->column($total)}" . self::FIRST_ROW . ":{$this->column($total)}{$lastRow}")->getNumberFormat()->setFormatCode('0.00%');

        $sheet->getStyle('A1:A3')->getFont()->setBold(true)->setSize(13);
        $sheet->getStyle("A5:{$last}{$lastRow}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle("D" . self::FIRST_ROW . ":{$last}{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("A5:{$last}6")->applyFromArray([
            'font'      => ['bold' => true],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D9EAF7']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->freezePane('D' . self::FIRST_ROW);

        return [];
    }

    private function totalColumn(): int
    {
        return self::FIRST_SCORE + 3 * count(DoctorKpi::LABELS);
    }

    private function column(int $index): string
    {
        return Coordinate::stringFromColumnIndex($index);
    }
}

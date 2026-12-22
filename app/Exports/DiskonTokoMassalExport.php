<?php

namespace App\Exports;

use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithDrawings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Excel berkop untuk pratinjau / daftar perubahan Diskon Toko massal. */
class DiskonTokoMassalExport implements FromArray, WithStyles, WithDrawings
{
    private const HEADER_ROW = 15;

    public function __construct(
        private string $kind, // preview | changes
        private array $rows,
        private array $info,
        private array $settings = []
    ) {
    }

    public function array(): array
    {
        return []; // seluruh isi ditulis di styles() supaya tipe tiap sel bisa diatur
    }

    public function styles(Worksheet $sheet)
    {
        $preview = $this->kind === 'preview';

        // kolom => [judul, lebar, kunci data, jenis]
        $columns = [
            'B' => ['No', 6, null, 'no'],
            'C' => ['Barcode', 18, 'code', 'text'],
            'D' => ['Nama Produk', 50, 'name', 'text'],
            'E' => ['Diskon Lama', 15, 'old_discount', 'center'],
            'F' => ['Diskon Baru', 15, 'new_discount', 'center'],
        ];
        if ($preview) {
            $columns['G'] = ['Harga Sebelum', 17, 'old_price', 'money'];
            $columns['H'] = ['Harga Sesudah', 17, 'new_price', 'money'];
        }
        $last = array_key_last($columns);

        // KOP
        $contact = trim(implode(' | ', array_filter([
            $this->settings['telp'] ?? '',
            $this->settings['email'] ?? '',
            $this->settings['website'] ?? '',
        ])));
        $kop = [
            2 => $this->settings['name'] ?? 'NAMA PERUSAHAAN',
            3 => $this->settings['address'] ?? 'ALAMAT',
            4 => $contact,
        ];
        $sheet->getRowDimension(1)->setRowHeight(50);
        foreach ($kop as $row => $text) {
            $sheet->setCellValueExplicit("D{$row}", (string) $text, DataType::TYPE_STRING);
            $sheet->mergeCells("D{$row}:{$last}{$row}");
            $sheet->getStyle("D{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);
        }
        $sheet->getStyle('D2')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle("B6:{$last}6")->getBorders()->getTop()->setBorderStyle(Border::BORDER_THICK);

        $sheet->setCellValue('B8', $preview ? 'PRATINJAU DISKON TOKO MASSAL' : 'DAFTAR PERUBAHAN DISKON TOKO MASSAL');
        $sheet->mergeCells("B8:{$last}8");
        $sheet->getStyle('B8')->getFont()->setBold(true)->setSize(12);
        $sheet->getStyle('B8')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $row = 10;
        foreach ($this->info as $label => $value) {
            $sheet->setCellValue("B{$row}", $label);
            $sheet->setCellValueExplicit("D{$row}", ': ' . $value, DataType::TYPE_STRING);
            $sheet->getStyle("B{$row}")->getFont()->setBold(true);
            $row++;
        }

        // TABEL
        $head = self::HEADER_ROW;
        foreach ($columns as $col => [$title, $width]) {
            $sheet->setCellValue("{$col}{$head}", $title);
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $sheet->getStyle("B{$head}:{$last}{$head}")->applyFromArray([
            'font' => ['bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '8EAADB']],
        ]);

        $row = $head;
        foreach (array_values($this->rows) as $i => $data) {
            $row++;
            foreach ($columns as $col => [, , $key, $type]) {
                $cell = "{$col}{$row}";
                if ($type === 'no') {
                    $sheet->setCellValue($cell, $i + 1);
                } elseif ($type === 'money') {
                    $sheet->setCellValue($cell, (float) ($data[$key] ?? 0));
                } else {
                    // Teks: barcode tidak berubah menjadi 4.89E+12 dan isi tidak dibaca sebagai rumus.
                    $sheet->setCellValueExplicit($cell, (string) ($data[$key] ?? '-'), DataType::TYPE_STRING);
                }
            }
        }

        $sheet->getStyle("B{$head}:{$last}{$row}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle("B{$head}:{$last}{$row}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

        if ($row > $head) {
            $first = $head + 1;
            $sheet->getStyle("B{$first}:B{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("D{$first}:D{$row}")->getAlignment()->setWrapText(true);
            $sheet->getStyle("E{$first}:F{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            if ($preview) {
                $sheet->getStyle("G{$first}:H{$row}")->getNumberFormat()->setFormatCode('"Rp "#,##0');
            }
        }

        $setup = $sheet->getPageSetup();
        $setup->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setFitToWidth(1)
            ->setFitToHeight(0);
        $setup->setRowsToRepeatAtTopByStartAndEnd($head, $head);
    }

    public function drawings()
    {
        $logo = $this->settings['logo'] ?? null;
        $path = $logo && Storage::disk('public')->exists($logo)
            ? Storage::disk('public')->path($logo)
            : public_path('img/logo.jpeg');

        if (! is_file($path)) {
            return [];
        }

        $drawing = new Drawing();
        $drawing->setName('Logo');
        $drawing->setPath($path);
        $drawing->setHeight(80);
        $drawing->setCoordinates('B2');

        return [$drawing];
    }
}

<?php

namespace App\Exports\LaporanToko;

use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use WeakMap;
use ZipArchive;

/**
 * Writer Xlsx yang membekukan HANYA baris header tabel.
 *
 * PhpSpreadsheet selalu menulis freeze mulai dari baris 1, sehingga kop dan info ikut beku.
 * Excel sebenarnya mendukung freeze mulai dari baris tertentu (topLeftCell pada sheetView,
 * ySplit = jumlah baris header), jadi XML sheet diperbaiki setelah file disimpan.
 */
class HeaderFreezeXlsx extends Xlsx
{
    /** @var WeakMap<Worksheet,array{int,int}>|null sheet => [baris header pertama, terakhir] */
    private static ?WeakMap $marks = null;

    public static function mark(Worksheet $sheet, int $top, int $bottom): void
    {
        self::$marks ??= new WeakMap();
        self::$marks[$sheet] = [$top, $bottom];
    }

    public function save($filename, int $flags = 0): void
    {
        parent::save($filename, $flags);

        // Hanya untuk path file biasa (Laravel Excel selalu menyimpan ke file sementara).
        if (self::$marks === null || ! is_string($filename) || ! is_file($filename)) {
            return;
        }

        $zip = new ZipArchive();
        if ($zip->open($filename) !== true) {
            throw new RuntimeException('Gagal membuka file Excel untuk mengatur freeze pane.');
        }

        foreach ($this->getSpreadsheet()->getAllSheets() as $index => $sheet) {
            if (! isset(self::$marks[$sheet])) {
                continue;
            }

            [$top, $bottom] = self::$marks[$sheet];
            $entry = 'xl/worksheets/sheet'.($index + 1).'.xml';
            $xml = $zip->getFromName($entry);
            if ($xml === false) {
                continue;
            }

            $xml = preg_replace_callback('#<sheetView\b([^>]*?)>(.*?)</sheetView>#s', function ($m) use ($top, $bottom) {
                $attr = preg_replace('#\s+topLeftCell="[^"]*"#', '', $m[1]);
                $body = preg_replace_callback('#<pane\b[^>]*?/>#', fn () => '<pane ySplit="'.($bottom - $top + 1)
                    .'" topLeftCell="A'.($bottom + 1).'" activePane="bottomLeft" state="frozen"/>', $m[2]);
                $body = preg_replace('#(<selection\b[^>]*?activeCell=")[^"]*(" sqref=")[^"]*"#', '${1}A'.($bottom + 1).'${2}A'.($bottom + 1).'"', $body);

                return '<sheetView topLeftCell="A'.$top.'"'.$attr.'>'.$body.'</sheetView>';
            }, $xml, 1);

            $zip->addFromString($entry, $xml);
        }

        $zip->close();
    }
}
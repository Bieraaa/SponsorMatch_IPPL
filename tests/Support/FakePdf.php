<?php

namespace Tests\Support;

use Illuminate\Http\UploadedFile;

/**
 * PDF minimal berisi lapisan teks nyata, dipakai untuk menguji validasi
 * keluaran terhadap teks sumber dan uji injeksi prompt.
 */
class FakePdf
{
    /**
     * PDF satu halaman dengan satu baris teks.
     */
    public static function withText(string $name, string $text): UploadedFile
    {
        return self::withLines($name, [$text]);
    }

    /**
     * PDF dengan beberapa baris teks, dipakai saat regex bergantung pada
     * awal baris (mis. label "Rangkaian Acara:" di baris tersendiri).
     *
     * @param  array<int, string>  $lines
     */
    public static function withLines(string $name, array $lines): UploadedFile
    {
        $font = 5;
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 '.$font.' 0 R >> >> >>',
            4 => self::contentObject(self::stream($lines)),
            $font => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];

        return self::buildObjects($objects, $name);
    }

    /**
     * PDF banyak halaman. Dipakai untuk menguji batas halaman dan pemotongan
     * teks pada dokumen panjang tanpa membuat berkas asli.
     *
     * @param  array<int, string>  $pages
     */
    public static function withPages(string $name, array $pages): UploadedFile
    {
        $count = max(1, count($pages));
        $font = 3 + ($count * 2);
        $kids = [];
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
        ];

        foreach (array_values($pages) as $index => $pageText) {
            $pageNumber = 3 + ($index * 2);
            $contentNumber = $pageNumber + 1;
            $kids[] = $pageNumber.' 0 R';
            $lines = preg_split('/\r\n|\r|\n/u', (string) $pageText) ?: [];

            $objects[$pageNumber] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] '
                .'/Contents '.$contentNumber.' 0 R /Resources << /Font << /F1 '.$font.' 0 R >> >> >>';
            $objects[$contentNumber] = self::contentObject(self::stream($lines));
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$count.' >>';
        $objects[$font] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';

        // Urutan objek harus 1, 2, 3, ... agar xref tetap valid.
        ksort($objects);

        return self::buildObjects($objects, $name);
    }

    /**
     * PDF dengan bagian awal, pengisi panjang, dan bagian akhir.
     *
     * Dipakai untuk memastikan pemotongan dokumen tetap mengirim RAB/rundown
     * yang berada di halaman terakhir.
     *
     * @param  array<int, string>  $openingLines
     * @param  array<int, string>  $tailLines
     */
    public static function withFiller(
        string $name,
        array $openingLines,
        string $filler,
        int $repeats,
        array $tailLines,
    ): UploadedFile {
        $lines = $openingLines;

        for ($i = 0; $i < $repeats; $i++) {
            $lines[] = $filler;
        }

        return self::withLines($name, array_merge($lines, $tailLines));
    }

    /**
     * PDF tanpa lapisan teks (mensimulasikan hasil pindai).
     */
    public static function scanned(string $name = 'scan.pdf'): UploadedFile
    {
        return self::raw($name, "%PDF-1.4\n% scan tanpa teks\n");
    }

    /**
     * Berkas mentah untuk simulasi PDF rusak/kosong/terlalu besar.
     */
    public static function raw(string $name, string $contents): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($path, $contents);

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }

    /**
     * @param  array<int, string>  $lines
     */
    private static function stream(array $lines): string
    {
        $stream = "BT\n/F1 12 Tf\n72 720 Td\n";

        foreach ($lines as $line) {
            $escaped = str_replace(
                ['\\', '(', ')', "\r", "\n"],
                ['\\\\', '\\(', '\\)', ' ', ' '],
                (string) $line,
            );
            $stream .= "({$escaped}) Tj\n0 -14 Td\n";
        }

        return $stream."ET\n";
    }

    private static function contentObject(string $stream): string
    {
        return '<< /Length '.strlen($stream)." >>\nstream\n{$stream}endstream";
    }

    /**
     * @param  array<int, string>  $objects
     */
    private static function buildObjects(array $objects, string $name): UploadedFile
    {
        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "{$number} 0 obj\n{$body}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        $pdf .= "trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xref}\n%%EOF\n";

        return self::raw($name, $pdf);
    }
}

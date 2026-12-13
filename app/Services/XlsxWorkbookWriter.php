<?php

namespace App\Services;

use RuntimeException;
use ZipArchive;

/**
 * Generator file Microsoft Excel (.xlsx) berbasis OOXML (ZipArchive) tanpa dependensi eksternal.
 * Menghasilkan workbook .xlsx valid dengan header bergaya Navy SafeTrack, border rapi,
 * auto-width kolom, serta escaping XML yang aman.
 */
class XlsxWorkbookWriter
{
    /**
     * Membuat file .xlsx sementara dan mengembalikan path absolutnya.
     *
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     */
    public function write(string $sheetName, array $headers, array $rows): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Ekstensi PHP ZipArchive tidak tersedia untuk membuat file .xlsx.');
        }

        $safeSheetName = $this->sanitizeSheetName($sheetName);
        $tempDir = storage_path('app/private/exports');

        if (! is_dir($tempDir) && ! @mkdir($tempDir, 0755, true) && ! is_dir($tempDir)) {
            throw new RuntimeException('Gagal menyiapkan direktori sementara ekspor Excel.');
        }

        $filePath = $tempDir . DIRECTORY_SEPARATOR . 'export_' . uniqid('', true) . '.xlsx';

        $zip = new ZipArchive();
        if ($zip->open($filePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Gagal membuat arsip file Excel (.xlsx).');
        }

        $zip->addFromString('[Content_Types].xml', $this->buildContentTypesXml());
        $zip->addFromString('_rels/.rels', $this->buildRootRelsXml());
        $zip->addFromString('xl/workbook.xml', $this->buildWorkbookXml($safeSheetName));
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->buildWorkbookRelsXml());
        $zip->addFromString('xl/styles.xml', $this->buildStylesXml());
        $zip->addFromString('xl/worksheets/sheet1.xml', $this->buildWorksheetXml($headers, $rows));

        if (! $zip->close()) {
            @unlink($filePath);
            throw new RuntimeException('Gagal menyelesaikan penulisan file Excel (.xlsx).');
        }

        if (! is_file($filePath) || filesize($filePath) === 0) {
            @unlink($filePath);
            throw new RuntimeException('File Excel (.xlsx) yang dihasilkan kosong atau tidak valid.');
        }

        return $filePath;
    }

    private function sanitizeSheetName(string $name): string
    {
        $clean = preg_replace('/[\\\\\/\?\*\:\[\]]+/', ' ', trim($name)) ?? 'Data';
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? 'Data');

        if ($clean === '') {
            $clean = 'Data';
        }

        return mb_substr($clean, 0, 31);
    }

    private function buildContentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';
    }

    private function buildRootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function buildWorkbookXml(string $sheetName): string
    {
        $escapedName = $this->escapeXml($sheetName);

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>'
            . '<sheet name="' . $escapedName . '" sheetId="1" r:id="rId1"/>'
            . '</sheets>'
            . '</workbook>';
    }

    private function buildWorkbookRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    /**
     * Style index:
     * 0 = default body cell
     * 1 = header cell (bold white on SafeTrack Navy #0F2A4A + border)
     * 2 = data cell with subtle border
     * 3 = zebra data cell (#F8FAFC + border)
     */
    private function buildStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="4">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF0F2A4A"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="2">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border>'
            . '<left style="thin"><color rgb="FFE2E8F0"/></left>'
            . '<right style="thin"><color rgb="FFE2E8F0"/></right>'
            . '<top style="thin"><color rgb="FFE2E8F0"/></top>'
            . '<bottom style="thin"><color rgb="FFE2E8F0"/></bottom>'
            . '<diagonal/>'
            . '</border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="4">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="3" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '</cellXfs>'
            . '</styleSheet>';
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function buildWorksheetXml(array $headers, array $rows): string
    {
        $colCount = count($headers);
        $colWidths = [];

        foreach ($headers as $idx => $header) {
            $colWidths[$idx] = max(12, mb_strlen((string) $header) + 4);
        }

        foreach ($rows as $row) {
            foreach (array_values($row) as $idx => $value) {
                $len = mb_strlen((string) ($value ?? ''));
                $colWidths[$idx] = min(48, max($colWidths[$idx] ?? 12, $len + 3));
            }
        }

        $colsXml = '<cols>';
        for ($i = 0; $i < $colCount; $i++) {
            $colIndex = $i + 1;
            $width = $colWidths[$i] ?? 15;
            $colsXml .= '<col min="' . $colIndex . '" max="' . $colIndex . '" width="' . $width . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        $sheetDataXml = '<sheetData>';

        // Baris 1: Header
        $sheetDataXml .= '<row r="1" ht="24" customHeight="1">';
        foreach (array_values($headers) as $colIdx => $header) {
            $ref = $this->columnLetter($colIdx) . '1';
            $sheetDataXml .= $this->buildStringCell($ref, (string) $header, 1);
        }
        $sheetDataXml .= '</row>';

        // Baris 2..N: Data
        foreach (array_values($rows) as $rowIdx => $row) {
            $excelRow = $rowIdx + 2;
            $styleIdx = ($rowIdx % 2 === 1) ? 3 : 2;
            $sheetDataXml .= '<row r="' . $excelRow . '">';

            foreach (array_values($row) as $colIdx => $value) {
                $ref = $this->columnLetter($colIdx) . $excelRow;
                if (is_int($value) || is_float($value)) {
                    $sheetDataXml .= '<c r="' . $ref . '" s="' . $styleIdx . '" t="n"><v>' . $value . '</v></c>';
                } else {
                    $sheetDataXml .= $this->buildStringCell($ref, (string) ($value ?? '-'), $styleIdx);
                }
            }

            $sheetDataXml .= '</row>';
        }

        $sheetDataXml .= '</sheetData>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $colsXml
            . $sheetDataXml
            . '</worksheet>';
    }

    private function buildStringCell(string $ref, string $value, int $styleIdx): string
    {
        $escaped = $this->escapeXml($value);

        return '<c r="' . $ref . '" s="' . $styleIdx . '" t="inlineStr"><is><t xml:space="preserve">'
            . $escaped
            . '</t></is></c>';
    }

    private function columnLetter(int $index): string
    {
        $letter = '';
        $num = $index + 1;

        while ($num > 0) {
            $mod = ($num - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $num = intdiv($num - 1, 26);
        }

        return $letter;
    }

    private function escapeXml(string $value): string
    {
        // Hapus karakter kontrol XML 1.0 yang ilegal
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';

        return htmlspecialchars($cleaned, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

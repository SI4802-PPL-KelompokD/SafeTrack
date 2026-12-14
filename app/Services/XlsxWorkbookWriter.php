<?php

namespace App\Services;

use RuntimeException;
use ZipArchive;

/**
 * Generator file Microsoft Excel (.xlsx) berbasis OOXML (ZipArchive) tanpa dependensi eksternal.
 */
class XlsxWorkbookWriter
{
    private const XML_HEADER = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

    /**
     * Membuat file .xlsx sementara dan mengembalikan path absolutnya.
     *
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     */
    public function write(string $sheetName, array $headers, array $rows): string
    {
        $filePath = $this->prepareExportPath();
        $zip = $this->openArchive($filePath);

        $zip->addFromString('[Content_Types].xml', $this->buildContentTypesXml());
        $zip->addFromString('_rels/.rels', $this->buildRootRelsXml());
        $zip->addFromString('xl/workbook.xml', $this->buildWorkbookXml($this->sanitizeSheetName($sheetName)));
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->buildWorkbookRelsXml());
        $zip->addFromString('xl/styles.xml', $this->buildStylesXml());
        $zip->addFromString('xl/worksheets/sheet1.xml', $this->buildWorksheetXml($headers, $rows));

        $this->finalizeArchive($zip, $filePath);

        return $filePath;
    }

    private function prepareExportPath(): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Ekstensi PHP ZipArchive tidak tersedia untuk membuat file .xlsx.');
        }

        $tempDir = storage_path('app/private/exports');
        if (! is_dir($tempDir) && ! @mkdir($tempDir, 0755, true) && ! is_dir($tempDir)) {
            throw new RuntimeException('Gagal menyiapkan direktori sementara ekspor Excel.');
        }

        return $tempDir . DIRECTORY_SEPARATOR . 'export_' . uniqid('', true) . '.xlsx';
    }

    private function openArchive(string $filePath): ZipArchive
    {
        $zip = new ZipArchive();
        if ($zip->open($filePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Gagal membuat arsip file Excel (.xlsx).');
        }

        return $zip;
    }

    private function finalizeArchive(ZipArchive $zip, string $filePath): void
    {
        if (! $zip->close() || ! is_file($filePath) || filesize($filePath) === 0) {
            @unlink($filePath);
            throw new RuntimeException('Gagal menyelesaikan penulisan file Excel (.xlsx).');
        }
    }

    private function sanitizeSheetName(string $name): string
    {
        $clean = preg_replace('/[\\\\\/\?\*\:\[\]]+/', ' ', trim($name)) ?? 'Data';
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? 'Data');

        return mb_substr($clean === '' ? 'Data' : $clean, 0, 31);
    }

    private function buildContentTypesXml(): string
    {
        return self::XML_HEADER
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
        return self::XML_HEADER
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function buildWorkbookXml(string $sheetName): string
    {
        return self::XML_HEADER
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . $this->escapeXml($sheetName) . '" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';
    }

    private function buildWorkbookRelsXml(): string
    {
        return self::XML_HEADER
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    private function buildStylesXml(): string
    {
        $fonts = '<fonts count="2">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '</fonts>';

        $fills = '<fills count="4">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF0F2A4A"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>';

        $borders = '<borders count="2">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border>'
            . '<left style="thin"><color rgb="FFE2E8F0"/></left><right style="thin"><color rgb="FFE2E8F0"/></right>'
            . '<top style="thin"><color rgb="FFE2E8F0"/></top><bottom style="thin"><color rgb="FFE2E8F0"/></bottom><diagonal/>'
            . '</border></borders>';

        $xfs = '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="4">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="3" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '</cellXfs>';

        return self::XML_HEADER . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $fonts . $fills . $borders . $xfs . '</styleSheet>';
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function buildWorksheetXml(array $headers, array $rows): string
    {
        $colsXml = $this->buildColumnsXml($this->calculateColumnWidths($headers, $rows));
        $sheetData = '<sheetData>'
            . $this->buildHeaderRowXml($headers)
            . $this->buildDataRowsXml($rows)
            . '</sheetData>';

        return self::XML_HEADER
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $colsXml . $sheetData . '</worksheet>';
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     * @return array<int, int>
     */
    private function calculateColumnWidths(array $headers, array $rows): array
    {
        $widths = [];
        foreach (array_values($headers) as $idx => $header) {
            $widths[$idx] = max(12, mb_strlen((string) $header) + 4);
        }

        foreach ($rows as $row) {
            foreach (array_values($row) as $idx => $value) {
                $len = mb_strlen((string) ($value ?? ''));
                $widths[$idx] = min(48, max($widths[$idx] ?? 12, $len + 3));
            }
        }

        return $widths;
    }

    /**
     * @param  array<int, int>  $widths
     */
    private function buildColumnsXml(array $widths): string
    {
        $xml = '<cols>';
        foreach ($widths as $idx => $width) {
            $col = $idx + 1;
            $xml .= '<col min="' . $col . '" max="' . $col . '" width="' . $width . '" customWidth="1"/>';
        }

        return $xml . '</cols>';
    }

    /**
     * @param  array<int, string>  $headers
     */
    private function buildHeaderRowXml(array $headers): string
    {
        $xml = '<row r="1" ht="24" customHeight="1">';
        foreach (array_values($headers) as $colIdx => $header) {
            $xml .= $this->buildStringCell($this->columnLetter($colIdx) . '1', (string) $header, 1);
        }

        return $xml . '</row>';
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function buildDataRowsXml(array $rows): string
    {
        $xml = '';
        foreach (array_values($rows) as $rowIdx => $row) {
            $excelRow = $rowIdx + 2;
            $styleIdx = ($rowIdx % 2 === 1) ? 3 : 2;
            $xml .= '<row r="' . $excelRow . '">';

            foreach (array_values($row) as $colIdx => $value) {
                $ref = $this->columnLetter($colIdx) . $excelRow;
                $xml .= $this->buildCellXml($ref, $value, $styleIdx);
            }

            $xml .= '</row>';
        }

        return $xml;
    }

    private function buildCellXml(string $ref, mixed $value, int $styleIdx): string
    {
        if (is_int($value) || is_float($value)) {
            return '<c r="' . $ref . '" s="' . $styleIdx . '" t="n"><v>' . $value . '</v></c>';
        }

        return $this->buildStringCell($ref, (string) ($value ?? '-'), $styleIdx);
    }

    private function buildStringCell(string $ref, string $value, int $styleIdx): string
    {
        return '<c r="' . $ref . '" s="' . $styleIdx . '" t="inlineStr"><is><t xml:space="preserve">'
            . $this->escapeXml($value) . '</t></is></c>';
    }

    private function columnLetter(int $index): string
    {
        $letter = '';
        $num = $index + 1;

        while ($num > 0) {
            $letter = chr(65 + (($num - 1) % 26)) . $letter;
            $num = intdiv($num - 1, 26);
        }

        return $letter;
    }

    private function escapeXml(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';

        return htmlspecialchars($cleaned, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

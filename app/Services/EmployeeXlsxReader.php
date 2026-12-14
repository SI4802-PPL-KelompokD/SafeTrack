<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

class EmployeeXlsxReader
{
    private function xml(ZipArchive $zip, string $entry): SimpleXMLElement
    {
        $content = $zip->getFromName($entry);
        if ($content === false || str_contains($content, '<!DOCTYPE')) {
            throw ValidationException::withMessages(['file' => 'Struktur file Excel tidak valid.']);
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET);
            if ($xml === false) {
                throw ValidationException::withMessages(['file' => 'Struktur file Excel tidak valid.']);
            }

            return $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return list<list<string>> */
    public function read(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages(['file' => 'File Excel tidak valid.']);
        }
        try {
            $this->validateArchiveSize($zip);
            $sheetPath = $this->firstSheetPath($zip);
            $shared = $this->sharedStrings($zip);

            return $this->sheetRows($this->xml($zip, $sheetPath), $shared);
        } finally {
            $zip->close();
        }
    }

    /** @param list<string> $shared
     * @return list<list<string>>
     */
    private function sheetRows(SimpleXMLElement $sheet, array $shared): array
    {
        $rows = [];
        $nikColumn = 'A';
        $columnCount = 0;
        foreach ($sheet->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') as $row) {
            $rowNumber = (int) $row['r'];
            if ($rowNumber < 1 || $rowNumber > 5001) {
                throw ValidationException::withMessages(['file' => 'Maksimal 5000 baris data.']);
            }
            while (count($rows) < $rowNumber - 1) {
                $rows[] = array_fill(0, $columnCount ?: 5, '');
            }
            $values = array_fill(0, $columnCount ?: 5, '');
            foreach ($row->xpath('./*[local-name()="c"]') as $cell) {
                $column = preg_replace('/\d/', '', (string) $cell['r']);
                $text = $this->cellText($cell, $shared);
                $type = (string) $cell['t'];
                if ($column === $nikColumn && count($rows) > 0 && $text !== '' && ! in_array($type, ['s', 'inlineStr', 'str'], true)) {
                    throw ValidationException::withMessages(['file' => 'Baris '.(string) $row['r'].': simpan NIK sebagai teks agar nol di depan terjaga.']);
                }
                $columnIndex = ord($column) - ord('A');
                if (count($rows) > 0 && $columnIndex >= $columnCount && $text === '') {
                    continue;
                }
                $values[$columnIndex] = $text;
            }
            if ($rows === []) {
                while ($values !== [] && end($values) === '') {
                    array_pop($values);
                }
                $columnCount = count($values);
                foreach ($values as $index => $header) {
                    if (mb_strtolower(trim(ltrim($header, "\xEF\xBB\xBF"))) === 'nik') {
                        $nikColumn = chr(ord('A') + $index);
                    }
                }
            }
            $rows[] = $values;
        }

        return $rows;
    }

    private function validateArchiveSize(ZipArchive $zip): void
    {
        $size = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $size += $zip->statIndex($index)['size'];
        }
        if ($size > 20 * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'Isi file Excel terlalu besar.']);
        }
    }

    private function firstSheetPath(ZipArchive $zip): string
    {
        $workbook = $this->xml($zip, 'xl/workbook.xml');
        $sheets = $workbook->xpath('//*[local-name()="sheet"]');
        if ($sheets === []) {
            throw ValidationException::withMessages(['file' => 'File Excel tidak memiliki lembar kerja.']);
        }
        $relationshipId = (string) ($sheets[0]?->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')->id ?? '');
        $relationships = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
        $sheetPath = '';
        foreach ($relationships->children() as $relationship) {
            if ((string) $relationship['Id'] === $relationshipId) {
                $target = (string) $relationship['Target'];
                $sheetPath = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
            }
        }

        return $sheetPath;
    }

    /** @return list<string> */
    private function sharedStrings(ZipArchive $zip): array
    {
        $shared = [];
        if ($zip->locateName('xl/sharedStrings.xml') !== false) {
            foreach ($this->xml($zip, 'xl/sharedStrings.xml')->xpath('//*[local-name()="si"]') as $item) {
                $shared[] = implode('', array_map(strval(...), $item->xpath('.//*[local-name()="t"]')));
            }
        }

        return $shared;
    }

    /** @param list<string> $shared */
    private function cellText(SimpleXMLElement $cell, array $shared): string
    {
        $column = preg_replace('/\d/', '', (string) $cell['r']);
        if (! in_array($column, ['A', 'B', 'C', 'D', 'E'], true) || $cell->xpath('./*[local-name()="f"]') !== []) {
            throw ValidationException::withMessages(['file' => 'Baris '.preg_replace('/[A-Z]/', '', (string) $cell['r']).': gunakan maksimal lima kolom data tanpa formula.']);
        }
        $type = (string) $cell['t'];
        $value = (string) ($cell->xpath('./*[local-name()="v"]')[0] ?? '');
        $text = match ($type) {
            's' => $shared[(int) $value] ?? '',
            'inlineStr' => implode('', array_map(strval(...), $cell->xpath('.//*[local-name()="t"]'))),
            default => $value,
        };

        return $text;
    }
}

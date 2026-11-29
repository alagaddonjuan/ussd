<?php

namespace App\Services;

use RuntimeException;
use ZipArchive;

class XlsxReportWriter
{
    private const XML_CONTROL_CHARS_REGEX = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    /**
     * Stream a two-sheet OOXML workbook (.xlsx) using constant memory without requiring ext-xmlwriter or /tmp access.
     *
     * @param  array<int, array<int, array{value: mixed, type?: string, style?: int}>>  $summaryRows
     * @param  array<int, float>  $summaryColWidths
     * @param  array<int, string>  $sessionHeaders
     * @param  iterable<int, array<int, array{value: mixed, type?: string, style?: int}>>  $sessionRows
     * @param  array<int, float>  $sessionColWidths
     */
    public function writeWorkbook(
        string $outputPath,
        array $summaryRows,
        array $summaryColWidths,
        array $sessionHeaders,
        iterable $sessionRows,
        array $sessionColWidths,
        bool $forcePurePhpZip = false
    ): string {
        $dir = dirname($outputPath);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Unable to create report output directory: {$dir}");
        }

        $token = bin2hex(random_bytes(8));
        $sheet1Tmp = $dir.DIRECTORY_SEPARATOR.".q4xlsx_s1_{$token}.xml";
        $sheet2Tmp = $dir.DIRECTORY_SEPARATOR.".q4xlsx_s2_{$token}.xml";

        try {
            $this->writeSummarySheetXml($sheet1Tmp, $summaryRows, $summaryColWidths);
            $this->writeSessionSheetXml($sheet2Tmp, $sessionHeaders, $sessionRows, $sessionColWidths);

            if (! $forcePurePhpZip && class_exists(ZipArchive::class)) {
                $this->packageWithZipArchive($outputPath, $sheet1Tmp, $sheet2Tmp);
            } else {
                $this->packageWithPurePhpZip($outputPath, [
                    ['name' => '[Content_Types].xml', 'data' => $this->contentTypesXml()],
                    ['name' => '_rels/.rels', 'data' => $this->rootRelsXml()],
                    ['name' => 'xl/workbook.xml', 'data' => $this->workbookXml()],
                    ['name' => 'xl/_rels/workbook.xml.rels', 'data' => $this->workbookRelsXml()],
                    ['name' => 'xl/styles.xml', 'data' => $this->stylesXml()],
                    ['name' => 'xl/worksheets/sheet1.xml', 'path' => $sheet1Tmp],
                    ['name' => 'xl/worksheets/sheet2.xml', 'path' => $sheet2Tmp],
                ]);
            }
        } finally {
            @unlink($sheet1Tmp);
            @unlink($sheet2Tmp);
        }

        return $outputPath;
    }

    protected function packageWithZipArchive(string $outputPath, string $sheet1Tmp, string $sheet2Tmp): void
    {
        $zip = new ZipArchive();
        $openResult = $zip->open($outputPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($openResult !== true) {
            throw new RuntimeException("Unable to open XLSX archive for writing: {$outputPath} (code {$openResult})");
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypesXml());
        $zip->addFromString('_rels/.rels', $this->rootRelsXml());
        $zip->addFromString('xl/workbook.xml', $this->workbookXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelsXml());
        $zip->addFromString('xl/styles.xml', $this->stylesXml());
        $zip->addFile($sheet1Tmp, 'xl/worksheets/sheet1.xml');
        $zip->addFile($sheet2Tmp, 'xl/worksheets/sheet2.xml');

        if (! $zip->close()) {
            throw new RuntimeException("Unable to finalize XLSX archive: {$outputPath}");
        }
    }

    /**
     * Pure-PHP ZIP container writer fallback for servers without ext-zip.
     *
     * @param  array<int, array{name: string, data?: string, path?: string}>  $entries
     */
    protected function packageWithPurePhpZip(string $outputPath, array $entries): void
    {
        $out = @fopen($outputPath, 'w+b');
        if ($out === false) {
            throw new RuntimeException("Unable to open XLSX archive for pure-PHP writing: {$outputPath}");
        }

        try {
            [$dosTime, $dosDate] = $this->dosTimestamp();
            $canStreamDeflate = function_exists('deflate_init') && function_exists('deflate_add');
            $canMemoryDeflate = function_exists('gzdeflate');
            $centralDirectory = [];

            foreach ($entries as $entry) {
                $name = $entry['name'];
                $offset = ftell($out);
                if ($offset === false) {
                    throw new RuntimeException("Unable to read stream offset while building XLSX: {$outputPath}");
                }

                if (isset($entry['data'])) {
                    $raw = $entry['data'];
                    $uncompSize = strlen($raw);
                    $crc = $this->uint32Crc32($raw);
                    if ($canMemoryDeflate) {
                        $compressed = gzdeflate($raw, 6);
                        if ($compressed === false) {
                            throw new RuntimeException("Unable to deflate ZIP entry: {$name}");
                        }
                        $method = 8;
                        $payload = $compressed;
                    } else {
                        $method = 0;
                        $payload = $raw;
                    }
                    $compSize = strlen($payload);

                    $this->writeAll($out, $this->localFileHeader($name, $method, $dosTime, $dosDate, $crc, $compSize, $uncompSize));
                    $this->writeAll($out, $payload);
                } else {
                    $path = $entry['path'] ?? '';
                    $in = @fopen($path, 'rb');
                    if ($in === false) {
                        throw new RuntimeException("Unable to read temporary worksheet XML: {$path}");
                    }

                    $method = $canStreamDeflate ? 8 : 0;
                    $this->writeAll($out, $this->localFileHeader($name, $method, $dosTime, $dosDate, 0, 0, 0));

                    $uncompSize = 0;
                    $compSize = 0;
                    $crcHash = hash_init('crc32b');
                    $deflate = $canStreamDeflate ? deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]) : null;
                    if ($canStreamDeflate && $deflate === false) {
                        throw new RuntimeException("Unable to initialize deflate stream for ZIP entry: {$name}");
                    }

                    try {
                        while (! feof($in)) {
                            $chunk = fread($in, 65536);
                            if ($chunk === false) {
                                throw new RuntimeException("Failed reading worksheet stream: {$path}");
                            }
                            if ($chunk === '') {
                                continue;
                            }
                            $uncompSize += strlen($chunk);
                            hash_update($crcHash, $chunk);

                            if ($deflate !== null) {
                                $compChunk = deflate_add($deflate, $chunk, ZLIB_NO_FLUSH);
                                if ($compChunk === false) {
                                    throw new RuntimeException("Failed deflating worksheet stream: {$name}");
                                }
                                if ($compChunk !== '') {
                                    $compSize += strlen($compChunk);
                                    $this->writeAll($out, $compChunk);
                                }
                            } else {
                                $compSize += strlen($chunk);
                                $this->writeAll($out, $chunk);
                            }
                        }

                        if ($deflate !== null) {
                            $tail = deflate_add($deflate, '', ZLIB_FINISH);
                            if ($tail === false) {
                                throw new RuntimeException("Failed finalizing deflate stream: {$name}");
                            }
                            if ($tail !== '') {
                                $compSize += strlen($tail);
                                $this->writeAll($out, $tail);
                            }
                        }
                    } finally {
                        fclose($in);
                    }

                    $crc = hexdec(hash_final($crcHash));

                    // Backfill CRC-32 and sizes in the 30-byte local header without Data Descriptor bit 3.
                    if (fseek($out, $offset + 14, SEEK_SET) !== 0) {
                        throw new RuntimeException("Unable to seek XLSX stream to update header for: {$name}");
                    }
                    $this->writeAll($out, pack('VVV', $crc, $compSize, $uncompSize));
                    if (fseek($out, 0, SEEK_END) !== 0) {
                        throw new RuntimeException("Unable to seek to end of XLSX stream for: {$name}");
                    }
                }

                $centralDirectory[] = $this->centralDirectoryHeader(
                    $name,
                    $method,
                    $dosTime,
                    $dosDate,
                    $crc,
                    $compSize,
                    $uncompSize,
                    $offset
                );
            }

            $cdStart = ftell($out);
            if ($cdStart === false) {
                throw new RuntimeException("Unable to determine central directory offset: {$outputPath}");
            }

            foreach ($centralDirectory as $cdRecord) {
                $this->writeAll($out, $cdRecord);
            }

            $cdEnd = ftell($out);
            if ($cdEnd === false) {
                throw new RuntimeException("Unable to determine central directory end: {$outputPath}");
            }

            $count = count($centralDirectory);
            $eocd = pack(
                'VvvvvVVv',
                0x06054B50,
                0,
                0,
                $count,
                $count,
                $cdEnd - $cdStart,
                $cdStart,
                0
            );
            $this->writeAll($out, $eocd);
        } finally {
            fclose($out);
        }
    }

    /**
     * @param  array<int, array<int, array{value: mixed, type?: string, style?: int}>>  $rows
     * @param  array<int, float>  $colWidths
     */
    protected function writeSummarySheetXml(string $tmpPath, array $rows, array $colWidths): void
    {
        $fp = @fopen($tmpPath, 'wb');
        if ($fp === false) {
            throw new RuntimeException("Unable to write summary worksheet XML: {$tmpPath}");
        }

        try {
            $buffer = '<?xml version="1.0" encoding="UTF-8"?>'
                .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .$this->columnsXml($colWidths)
                .'<sheetData>';

            foreach ($rows as $rowIndex => $cells) {
                $excelRow = $rowIndex + 1;
                $rowAttrs = $excelRow === 1 ? ' ht="26" customHeight="1"' : '';
                $buffer .= '<row r="'.$excelRow.'"'.$rowAttrs.'>';
                foreach ($cells as $colIndex => $cell) {
                    if (! is_array($cell)) {
                        continue;
                    }
                    $buffer .= $this->cellXml(
                        $this->colLetter($colIndex).$excelRow,
                        $cell['value'] ?? '',
                        $cell['type'] ?? 's',
                        (int) ($cell['style'] ?? 0)
                    );
                }
                $buffer .= '</row>';

                if (strlen($buffer) >= 65536) {
                    $this->writeAll($fp, $buffer);
                    $buffer = '';
                }
            }

            $buffer .= '</sheetData></worksheet>';
            $this->writeAll($fp, $buffer);
        } finally {
            fclose($fp);
        }
    }

    /**
     * @param  array<int, string>  $headers
     * @param  iterable<int, array<int, array{value: mixed, type?: string, style?: int}>>  $rows
     * @param  array<int, float>  $colWidths
     */
    protected function writeSessionSheetXml(string $tmpPath, array $headers, iterable $rows, array $colWidths): void
    {
        $fp = @fopen($tmpPath, 'wb');
        if ($fp === false) {
            throw new RuntimeException("Unable to write session worksheet XML: {$tmpPath}");
        }

        try {
            $buffer = '<?xml version="1.0" encoding="UTF-8"?>'
                .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
                .$this->columnsXml($colWidths)
                .'<sheetData>';

            // Header row (row 1)
            $buffer .= '<row r="1" ht="22" customHeight="1">';
            foreach ($headers as $colIndex => $headerText) {
                $buffer .= $this->cellXml($this->colLetter($colIndex).'1', $headerText, 's', 2);
            }
            $buffer .= '</row>';

            $excelRow = 2;
            foreach ($rows as $rowCells) {
                $buffer .= '<row r="'.$excelRow.'">';
                $striped = ($excelRow % 2 === 1);
                foreach ($rowCells as $colIndex => $cell) {
                    $defaultStyle = $striped ? 5 : 4;
                    $type = $cell['type'] ?? 's';
                    $style = (int) ($cell['style'] ?? ($type === 'n' ? 6 : $defaultStyle));
                    $buffer .= $this->cellXml(
                        $this->colLetter($colIndex).$excelRow,
                        $cell['value'] ?? '',
                        $type,
                        $style
                    );
                }
                $buffer .= '</row>';
                $excelRow++;

                if (strlen($buffer) >= 65536) {
                    $this->writeAll($fp, $buffer);
                    $buffer = '';
                }
            }

            $buffer .= '</sheetData></worksheet>';
            $this->writeAll($fp, $buffer);
        } finally {
            fclose($fp);
        }
    }

    /**
     * @param  array<int, float>  $colWidths
     */
    protected function columnsXml(array $colWidths): string
    {
        if ($colWidths === []) {
            return '';
        }

        $xml = '<cols>';
        foreach ($colWidths as $idx => $width) {
            $colNum = $idx + 1;
            $xml .= '<col min="'.$colNum.'" max="'.$colNum.'" width="'.$width.'" customWidth="1"/>';
        }

        return $xml.'</cols>';
    }

    protected function cellXml(string $ref, mixed $value, string $type, int $styleId): string
    {
        $styleAttr = $styleId > 0 ? ' s="'.$styleId.'"' : '';

        if ($type === 'n' && is_numeric($value)) {
            $num = (float) $value;
            if (is_finite($num)) {
                $cleanNum = ltrim(trim((string) $value), '+');

                return '<c r="'.$ref.'"'.$styleAttr.' t="n"><v>'.$cleanNum.'</v></c>';
            }
        }

        $str = $this->sanitizeXmlString((string) $value);
        $preserve = ($str !== '' && (trim($str) !== $str || str_contains($str, "\n")))
            ? ' xml:space="preserve"'
            : '';
        $escaped = htmlspecialchars($str, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<c r="'.$ref.'"'.$styleAttr.' t="inlineStr"><is><t'.$preserve.'>'.$escaped.'</t></is></c>';
    }

    protected function sanitizeXmlString(string $value): string
    {
        $clean = preg_replace(self::XML_CONTROL_CHARS_REGEX, '', $value);

        return $clean ?? '';
    }

    /**
     * @param  resource  $fp
     */
    protected function writeAll($fp, string $bytes): void
    {
        $total = strlen($bytes);
        $written = 0;
        while ($written < $total) {
            $chunk = fwrite($fp, $written === 0 ? $bytes : substr($bytes, $written));
            if ($chunk === false || $chunk === 0) {
                throw new RuntimeException('Failed writing bytes to report stream.');
            }
            $written += $chunk;
        }
    }

    protected function uint32Crc32(string $data): int
    {
        return hexdec(hash('crc32b', $data));
    }

    /**
     * @return array{0: int, 1: int}
     */
    protected function dosTimestamp(): array
    {
        $t = getdate();
        $year = max(1980, (int) $t['year']);
        $dosTime = (((int) $t['hours']) << 11) | (((int) $t['minutes']) << 5) | (((int) $t['seconds']) >> 1);
        $dosDate = (($year - 1980) << 9) | (((int) $t['mon']) << 5) | ((int) $t['mday']);

        return [$dosTime, $dosDate];
    }

    protected function localFileHeader(
        string $name,
        int $method,
        int $dosTime,
        int $dosDate,
        int $crc,
        int $compSize,
        int $uncompSize
    ): string {
        return pack(
            'VvvvvvVVVvv',
            0x04034B50,
            20,
            0,
            $method,
            $dosTime,
            $dosDate,
            $crc,
            $compSize,
            $uncompSize,
            strlen($name),
            0
        ).$name;
    }

    protected function centralDirectoryHeader(
        string $name,
        int $method,
        int $dosTime,
        int $dosDate,
        int $crc,
        int $compSize,
        int $uncompSize,
        int $offset
    ): string {
        return pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014B50,
            20,
            20,
            0,
            $method,
            $dosTime,
            $dosDate,
            $crc,
            $compSize,
            $uncompSize,
            strlen($name),
            0,
            0,
            0,
            0,
            0,
            $offset
        ).$name;
    }

    protected function colLetter(int $index): string
    {
        $letter = '';
        $n = $index + 1;
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letter = chr(65 + $rem).$letter;
            $n = intdiv($n - 1, 26);
        }

        return $letter;
    }

    protected function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>';
    }

    protected function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    protected function workbookXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'
            .'<sheet name="Dashboard Summary" sheetId="1" r:id="rId1"/>'
            .'<sheet name="Session Data" sheetId="2" r:id="rId2"/>'
            .'</sheets>'
            .'</workbook>';
    }

    protected function workbookRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
            .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    protected function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="5">'
            .'<font><sz val="11"/><color rgb="FF1F2937"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="14"/><color rgb="FF0B3A75"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FF0B3A75"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FF0878F8"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="5">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFEBF3FE"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF0B3A75"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="2">'
            .'<border><left/><right/><top/><bottom/><diagonal/></border>'
            .'<border>'
            .'<left style="thin"><color rgb="FFD1D5DB"/></left>'
            .'<right style="thin"><color rgb="FFD1D5DB"/></right>'
            .'<top style="thin"><color rgb="FFD1D5DB"/></top>'
            .'<bottom style="thin"><color rgb="FFD1D5DB"/></bottom>'
            .'<diagonal/>'
            .'</border>'
            .'</borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="8">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="3" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1"/>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/>'
            .'<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1"/>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="right"/></xf>'
            .'<xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }
}

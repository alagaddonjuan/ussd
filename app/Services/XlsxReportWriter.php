<?php

namespace App\Services;

use RuntimeException;
use XMLWriter;
use ZipArchive;

class XlsxReportWriter
{
    /**
     * Stream a two-sheet OOXML workbook (.xlsx) using constant memory via XMLWriter temp files.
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
        array $sessionColWidths
    ): string {
        $dir = dirname($outputPath);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Unable to create report output directory: {$dir}");
        }

        $sheet1Tmp = tempnam(sys_get_temp_dir(), 'q4xlsx_s1_');
        $sheet2Tmp = tempnam(sys_get_temp_dir(), 'q4xlsx_s2_');
        if ($sheet1Tmp === false || $sheet2Tmp === false) {
            throw new RuntimeException('Unable to allocate temporary worksheet files.');
        }

        try {
            $this->writeSummarySheetXml($sheet1Tmp, $summaryRows, $summaryColWidths);
            $this->writeSessionSheetXml($sheet2Tmp, $sessionHeaders, $sessionRows, $sessionColWidths);

            $zip = new ZipArchive();
            if ($zip->open($outputPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException("Unable to open XLSX archive for writing: {$outputPath}");
            }

            $zip->addFromString('[Content_Types].xml', $this->contentTypesXml());
            $zip->addFromString('_rels/.rels', $this->rootRelsXml());
            $zip->addFromString('xl/workbook.xml', $this->workbookXml());
            $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelsXml());
            $zip->addFromString('xl/styles.xml', $this->stylesXml());
            $zip->addFile($sheet1Tmp, 'xl/worksheets/sheet1.xml');
            $zip->addFile($sheet2Tmp, 'xl/worksheets/sheet2.xml');
            $zip->close();
        } finally {
            @unlink($sheet1Tmp);
            @unlink($sheet2Tmp);
        }

        return $outputPath;
    }

    /**
     * @param  array<int, array<int, array{value: mixed, type?: string, style?: int}>>  $rows
     * @param  array<int, float>  $colWidths
     */
    protected function writeSummarySheetXml(string $tmpPath, array $rows, array $colWidths): void
    {
        $xw = new XMLWriter();
        $xw->openUri($tmpPath);
        $xw->startDocument('1.0', 'UTF-8');
        $xw->startElement('worksheet');
        $xw->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        $this->writeColumnsXml($xw, $colWidths);

        $xw->startElement('sheetData');
        foreach ($rows as $rowIndex => $cells) {
            $excelRow = $rowIndex + 1;
            $xw->startElement('row');
            $xw->writeAttribute('r', (string) $excelRow);
            if ($excelRow === 1) {
                $xw->writeAttribute('ht', '26');
                $xw->writeAttribute('customHeight', '1');
            }
            foreach ($cells as $colIndex => $cell) {
                if (! is_array($cell)) {
                    continue;
                }
                $this->writeCellXml(
                    $xw,
                    $this->colLetter($colIndex).$excelRow,
                    $cell['value'] ?? '',
                    $cell['type'] ?? 's',
                    (int) ($cell['style'] ?? 0)
                );
            }
            $xw->endElement();
        }
        $xw->endElement();
        $xw->endElement();
        $xw->endDocument();
        $xw->flush();
    }

    /**
     * @param  array<int, string>  $headers
     * @param  iterable<int, array<int, array{value: mixed, type?: string, style?: int}>>  $rows
     * @param  array<int, float>  $colWidths
     */
    protected function writeSessionSheetXml(string $tmpPath, array $headers, iterable $rows, array $colWidths): void
    {
        $xw = new XMLWriter();
        $xw->openUri($tmpPath);
        $xw->startDocument('1.0', 'UTF-8');
        $xw->startElement('worksheet');
        $xw->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        // Freeze top header row on Session Data sheet
        $xw->startElement('sheetViews');
        $xw->startElement('sheetView');
        $xw->writeAttribute('workbookViewId', '0');
        $xw->startElement('pane');
        $xw->writeAttribute('ySplit', '1');
        $xw->writeAttribute('topLeftCell', 'A2');
        $xw->writeAttribute('activePane', 'bottomLeft');
        $xw->writeAttribute('state', 'frozen');
        $xw->endElement();
        $xw->endElement();
        $xw->endElement();

        $this->writeColumnsXml($xw, $colWidths);

        $xw->startElement('sheetData');

        // Header row (row 1)
        $xw->startElement('row');
        $xw->writeAttribute('r', '1');
        $xw->writeAttribute('ht', '22');
        $xw->writeAttribute('customHeight', '1');
        foreach ($headers as $colIndex => $headerText) {
            $this->writeCellXml($xw, $this->colLetter($colIndex).'1', $headerText, 's', 2);
        }
        $xw->endElement();

        $excelRow = 2;
        foreach ($rows as $rowCells) {
            $xw->startElement('row');
            $xw->writeAttribute('r', (string) $excelRow);
            $striped = ($excelRow % 2 === 1);
            foreach ($rowCells as $colIndex => $cell) {
                $defaultStyle = $striped ? 5 : 4;
                $type = $cell['type'] ?? 's';
                $style = (int) ($cell['style'] ?? ($type === 'n' ? 6 : $defaultStyle));
                $this->writeCellXml(
                    $xw,
                    $this->colLetter($colIndex).$excelRow,
                    $cell['value'] ?? '',
                    $type,
                    $style
                );
            }
            $xw->endElement();
            $excelRow++;
        }

        $xw->endElement();
        $xw->endElement();
        $xw->endDocument();
        $xw->flush();
    }

    /**
     * @param  array<int, float>  $colWidths
     */
    protected function writeColumnsXml(XMLWriter $xw, array $colWidths): void
    {
        if ($colWidths === []) {
            return;
        }

        $xw->startElement('cols');
        foreach ($colWidths as $idx => $width) {
            $colNum = $idx + 1;
            $xw->startElement('col');
            $xw->writeAttribute('min', (string) $colNum);
            $xw->writeAttribute('max', (string) $colNum);
            $xw->writeAttribute('width', (string) $width);
            $xw->writeAttribute('customWidth', '1');
            $xw->endElement();
        }
        $xw->endElement();
    }

    protected function writeCellXml(XMLWriter $xw, string $ref, mixed $value, string $type, int $styleId): void
    {
        $xw->startElement('c');
        $xw->writeAttribute('r', $ref);
        if ($styleId > 0) {
            $xw->writeAttribute('s', (string) $styleId);
        }

        if ($type === 'n' && is_numeric($value)) {
            $xw->writeAttribute('t', 'n');
            $xw->writeElement('v', (string) $value);
            $xw->endElement();

            return;
        }

        $str = $this->sanitizeXmlString((string) $value);
        $xw->writeAttribute('t', 'inlineStr');
        $xw->startElement('is');
        $xw->startElement('t');
        if ($str !== '' && (trim($str) !== $str || str_contains($str, "\n"))) {
            $xw->writeAttribute('xml:space', 'preserve');
        }
        $xw->text($str);
        $xw->endElement();
        $xw->endElement();
        $xw->endElement();
    }

    protected function sanitizeXmlString(string $value): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        return $clean ?? '';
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

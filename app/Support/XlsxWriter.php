<?php

namespace App\Support;

use App\Services\ReportExporter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/**
 * Writes rows out as an .xlsx a shop can open and edit (#150, #151).
 *
 * The counterpart to {@see XlsxReader}, and the same reasoning: the format is
 * a zip of XML, this writes the handful of parts a plain grid needs, and a
 * spreadsheet library would be a large dependency for the job.
 *
 * ⚠️ NOT {@see ReportExporter}, which also writes xlsx. That one
 * writes a REPORT — a title block, a period line, a totals row in bold — and is
 * gated behind a paid feature. This writes a bare grid whose first row is the
 * header the importer reads back. Bending the report writer into both shapes
 * would give the catalogue template a title row that the importer would then
 * have to learn to skip, and a header the shop must not rename sitting under
 * decoration it might.
 *
 * ⚠️ EVERY CELL GOES OUT AS TEXT, including the prices. A template is a thing
 * to be filled in and sent back, and the reader turns the strings into numbers
 * on the way in. Writing 45.50 as a number instead invites Excel to apply a
 * locale: in some the cell comes back "45,50", and a price list that silently
 * becomes forty-five rupees is worse than one that refuses to import.
 */
final class XlsxWriter
{
    /**
     * @param  list<list<string|null>>  $rows  first row is the header
     */
    public static function download(string $filename, array $rows): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'sheet').'.xlsx';
        $zip = new ZipArchive;

        abort_unless(
            $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true,
            500,
            'Could not build the spreadsheet.',
        );

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Products" sheetId="1" r:id="rId1"/></sheets></workbook>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>');

        // Two styles: plain, and bold for the header row.
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="1"><fill><patternFill patternType="none"/></fill></fills>'
            .'<borders count="1"><border/></borders>'
            .'<cellStyleXfs count="1"><xf/></cellStyleXfs>'
            .'<cellXfs count="2"><xf xfId="0"/><xf xfId="0" fontId="1" applyFont="1"/></cellXfs>'
            .'</styleSheet>');

        $zip->addFromString('xl/worksheets/sheet1.xml', self::sheet($rows));
        $zip->close();

        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    /** @param list<list<string|null>> $rows */
    private static function sheet(array $rows): string
    {
        $xml = '';
        $line = 0;

        foreach ($rows as $row) {
            $line++;
            $cells = '';

            foreach (array_values($row) as $index => $value) {
                if ($value === null || $value === '') {
                    continue;
                }

                $cells .= '<c r="'.self::letter($index).$line.'" s="'.($line === 1 ? 1 : 0).'" t="inlineStr">'
                    .'<is><t xml:space="preserve">'
                    .htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                    .'</t></is></c>';
            }

            $xml .= '<row r="'.$line.'">'.$cells.'</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetData>'.$xml.'</sheetData></worksheet>';
    }

    /** 0 → A, 26 → AA. Base-26 with no zero digit. */
    private static function letter(int $index): string
    {
        $letters = '';

        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(65 + (($n - 1) % 26)).$letters;
        }

        return $letters;
    }
}

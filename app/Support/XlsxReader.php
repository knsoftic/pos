<?php

namespace App\Support;

use App\Services\ReportExporter;
use SimpleXMLElement;
use ZipArchive;

/**
 * Reads the first sheet of an .xlsx file into plain rows of strings (#150).
 *
 * ================= WHY BY HAND, AGAIN =================
 * {@see ReportExporter} already WRITES xlsx with ZipArchive and
 * no library, for the same reason {@see Ean13} draws its own bars: the format
 * is a zip of XML, the part of it a catalogue needs is small, and a spreadsheet
 * dependency is a large surface to audit and keep current for the sake of
 * reading a column of product names.
 *
 * ⚠️ READING IS NOT WRITING'S MIRROR. Our own writer emits inline strings,
 * which would make a reader that only understands those pass every test we
 * write and fail on every file a shop actually sends. Excel, LibreOffice and
 * Google Sheets all write a SHARED-STRINGS table instead: the cell holds an
 * index and the text lives in a separate part. Both are handled here, and the
 * tests feed in files of both shapes.
 *
 * ================= THE BUG THIS FORMAT INVITES =================
 * ⚠️ A CELL'S COLUMN COMES FROM ITS REFERENCE, NOT ITS POSITION.
 *
 * An empty cell is usually not written at all. A row with nothing in column C
 * is `<c r="A1">…<c r="B1">…<c r="D1">…` — four columns, three cells. Reading
 * them in order puts D's value under C, and every column after it shifts left.
 * On a price list that silently files the selling price as the cost and the
 * barcode as the price: no error, plausible numbers, wrong shop.
 *
 * So every cell is placed by decoding the letters in its `r` attribute, and
 * gaps are filled with empty strings.
 *
 * ================= WHAT THIS DELIBERATELY DOES NOT DO =================
 * Dates. Excel stores them as a serial number with the format held in a styles
 * part, so "2026-01-05" arrives as 46027 and there is no way to tell it from
 * the number 46027 without reading the style. The catalogue import has no date
 * column, so rather than guess, numbers come through as numbers. A column that
 * needs real dates must teach this class about styles first.
 */
final class XlsxReader
{
    /** Anything larger is not a catalogue; it is a mistake or an attack. */
    private const MAX_CELLS = 2_000_000;

    /**
     * ⚠️ THE NAMESPACE, AND WHY EVERY LOOKUP GOES THROUGH IT.
     *
     * Both of these are valid OOXML and mean exactly the same thing:
     *
     *     <worksheet xmlns="…/spreadsheetml/2006/main">   <sheetData><row>
     *     <x:worksheet xmlns:x="…/spreadsheetml/2006/main">   <x:sheetData><x:row>
     *
     * Excel writes the first. Plenty of generators -- ClosedXML, several Python
     * and .NET writers, whatever produced the file that exposed this -- write
     * the second. SimpleXML's plain `->sheetData` only ever finds the first, so
     * a reader written against Excel's output reads a prefixed workbook as
     * EMPTY: no error, no rows, "that file has a header but no rows".
     *
     * Asking for children by namespace URI finds either, because the prefix is
     * just a local nickname for this string.
     */
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const NS_PACKAGE_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const NS_DOC_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /**
     * The first worksheet, as a list of rows of strings.
     *
     * @return list<list<string>>
     *
     * @throws \RuntimeException when the file is not a readable workbook
     */
    public static function rows(string $path): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            throw new \RuntimeException('That file is not a readable .xlsx workbook.');
        }

        try {
            $sheetXml = $zip->getFromName(self::firstSheetPath($zip));

            if ($sheetXml === false) {
                throw new \RuntimeException('That workbook has no readable sheet.');
            }

            return self::parseSheet($sheetXml, self::sharedStrings($zip));
        } finally {
            $zip->close();
        }
    }

    /** Is this file an xlsx at all? Used to pick a parser, never to trust one. */
    public static function looksLikeXlsx(string $path): bool
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            return false;
        }

        $found = $zip->locateName('xl/workbook.xml') !== false;
        $zip->close();

        return $found;
    }

    // ------------------------------------------------------------- internals

    /**
     * Where the first sheet actually lives.
     *
     * ⚠️ Not assumed to be `xl/worksheets/sheet1.xml`. A workbook saved after
     * sheets were added and deleted can have its first tab in sheet3.xml, and
     * guessing would read whichever sheet happens to be named sheet1 — a
     * different set of numbers, with no error to show for it.
     */
    private static function firstSheetPath(ZipArchive $zip): string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');

        if ($workbook === false || $rels === false) {
            return 'xl/worksheets/sheet1.xml';
        }

        $book = self::xml($workbook)->children(self::NS);
        $sheet = $book->sheets->children(self::NS)->sheet[0] ?? null;

        if ($sheet === null) {
            return 'xl/worksheets/sheet1.xml';
        }

        $id = (string) ($sheet->attributes(self::NS_DOC_REL)->id ?? '');

        foreach (self::xml($rels)->children(self::NS_PACKAGE_REL)->Relationship as $relationship) {
            if ((string) $relationship['Id'] !== $id) {
                continue;
            }

            $target = ltrim((string) $relationship['Target'], '/');

            return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /**
     * The shared-strings table: how every real spreadsheet program stores text.
     *
     * @return list<string>
     */
    private static function sharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');

        if ($xml === false) {
            return [];
        }

        $strings = [];

        foreach (self::xml($xml)->children(self::NS)->si as $item) {
            // A single <t>, or several when the cell has mixed formatting —
            // "Surf **Excel** 1kg" arrives as three runs and must come back as
            // one string, not as "Surf".
            $parts = $item->children(self::NS);

            $strings[] = isset($parts->t) && count($parts->r) === 0
                ? (string) $parts->t
                : implode('', array_map(
                    fn ($run) => (string) $run->children(self::NS)->t,
                    iterator_to_array($parts->r, false),
                ));
        }

        return $strings;
    }

    /**
     * @param  list<string>  $shared
     * @return list<list<string>>
     */
    private static function parseSheet(string $xml, array $shared): array
    {
        $sheet = self::xml($xml)->children(self::NS);
        $rows = [];
        $cells = 0;

        foreach ($sheet->sheetData->children(self::NS)->row as $row) {
            $values = [];

            foreach ($row->children(self::NS)->c as $cell) {
                if (++$cells > self::MAX_CELLS) {
                    throw new \RuntimeException('That workbook is too large to import.');
                }

                /*
                 | ⚠️ `attributes()`, not `$cell['r']`.
                 |
                 | After children(NS) the element's current namespace IS that
                 | URI, and $cell['r'] then looks for an attribute in it. But
                 | `r` and `t` carry no namespace at all, so the lookup finds
                 | nothing and every cell reports column 0 -- each one
                 | overwriting the last, leaving a single value per row. The
                 | file parses, the rows are counted, and the catalogue comes
                 | out as one column of whatever happened to be last.
                 */
                $index = self::columnIndex((string) ($cell->attributes()['r'] ?? ''));
                $values[$index] = self::cellValue($cell, $shared);
            }

            if ($values === []) {
                // A row element with no cells is a blank line, and a blank line
                // in the middle of a sheet is ordinary — keep its place.
                $rows[] = [];

                continue;
            }

            // Fill the gaps the format leaves out, so column 5 stays column 5.
            $width = max(array_keys($values)) + 1;
            $line = [];

            for ($i = 0; $i < $width; $i++) {
                $line[] = $values[$i] ?? '';
            }

            $rows[] = $line;
        }

        return $rows;
    }

    /** @param list<string> $shared */
    private static function cellValue(SimpleXMLElement $cell, array $shared): string
    {
        $type = (string) ($cell->attributes()['t'] ?? '');
        $parts = $cell->children(self::NS);

        return match ($type) {
            // Shared string: the cell holds an index into the table.
            's' => $shared[(int) $parts->v] ?? '',
            // Inline string: the text is right here. This is what we write.
            'inlineStr' => isset($parts->is->children(self::NS)->t) && count($parts->is->children(self::NS)->r) === 0
                ? (string) $parts->is->children(self::NS)->t
                : implode('', array_map(
                    fn ($run) => (string) $run->children(self::NS)->t,
                    iterator_to_array($parts->is->children(self::NS)->r ?? [], false),
                )),
            // A formula's cached text result.
            'str' => (string) $parts->v,
            // TRUE/FALSE land as 1/0; the import reads those for its flags.
            'b' => ((string) $parts->v) === '1' ? '1' : '0',
            // An error cell (#DIV/0!) is not a value. Empty beats a label that
            // would be imported as a product name.
            'e' => '',
            default => (string) ($parts->v ?? ''),
        };
    }

    /** "BC12" → 54. Letters are base-26 with no zero, which is the catch. */
    private static function columnIndex(string $reference): int
    {
        $letters = rtrim(preg_replace('/[^A-Za-z]/', '', $reference));

        if ($letters === '') {
            return 0;
        }

        $index = 0;

        foreach (str_split(strtoupper($letters)) as $letter) {
            $index = ($index * 26) + (ord($letter) - 64);
        }

        return $index - 1;
    }

    private static function xml(string $source): SimpleXMLElement
    {
        /*
         | ⚠️ LIBXML_NONET, and the file is untrusted by definition — it arrived
         | from a shop's own machine. An XML part can declare an external entity
         | pointing at a local path or a URL; parsed, that reads the server's
         | files into a cell. PHP 8 disables entity loading by default, and this
         | says so out loud rather than relying on a default staying put.
         */
        $xml = simplexml_load_string($source, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOENT & 0);

        if ($xml === false) {
            throw new \RuntimeException('That workbook could not be read.');
        }

        return $xml;
    }
}

<?php

namespace Tests\Feature\Catalog;

use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\ProductImportService;
use App\Support\XlsxReader;
use Illuminate\Http\UploadedFile;
use ZipArchive;

/**
 * Importing the catalogue from an Excel file (#150).
 *
 * ================= WHY THIS EXISTS =================
 * A shop's price list is an .xlsx. Before this, the import took CSV only, and
 * "save it as CSV first" is a step that loses people: Excel's Save As offers
 * four CSV entries, two of them mangle Urdu, and the one that does not is not
 * the default. So the file they already have is the one to accept.
 *
 * ⚠️ THE TRAP THESE TESTS ARE SHAPED AROUND: our own exporter writes INLINE
 * strings, while Excel, LibreOffice and Google Sheets all write a SHARED-STRINGS
 * table. A reader built only against our own output would pass everything we
 * wrote and fail on every file a shop actually sends. So the fixtures below are
 * built in both shapes, by hand, the way each program really does it.
 */
class ExcelImportTest extends CatalogTest
{
    // ═══════════════════════════════════════════════ the reader on its own

    public function test_it_reads_the_shared_strings_table_that_excel_writes(): void
    {
        $path = $this->workbook([
            ['name', 'sku', 'selling_price'],
            ['Sugar 1kg', 'SUG-1KG', '285'],
        ], shared: true);

        $this->assertSame([
            ['name', 'sku', 'selling_price'],
            ['Sugar 1kg', 'SUG-1KG', '285'],
        ], XlsxReader::rows($path));
    }

    public function test_it_reads_the_inline_strings_our_own_exporter_writes(): void
    {
        $path = $this->workbook([
            ['name', 'sku', 'selling_price'],
            ['Sugar 1kg', 'SUG-1KG', '285'],
        ], shared: false);

        $this->assertSame([
            ['name', 'sku', 'selling_price'],
            ['Sugar 1kg', 'SUG-1KG', '285'],
        ], XlsxReader::rows($path));
    }

    public function test_an_empty_cell_does_not_shift_the_columns_after_it(): void
    {
        /*
         | ⚠️ THE BUG THE FORMAT INVITES, and the one that would hurt most.
         |
         | An empty cell is usually not written at all, so a row missing its
         | brand is three cells for four columns. Reading them in order slides
         | the price into the brand column and the next value into the price.
         |
         | Nothing errors. The numbers are plausible. The shop finds out when
         | the till charges 0 for a tin of ghee.
         */
        $path = $this->workbook([
            ['name', 'sku', 'brand', 'selling_price'],
            ['Sugar 1kg', 'SUG-1KG', '', '285'],
        ], shared: true);

        $rows = XlsxReader::rows($path);

        $this->assertSame(['Sugar 1kg', 'SUG-1KG', '', '285'], $rows[1]);
        $this->assertSame('285', $rows[1][3], 'The price must stay in the price column.');
    }

    public function test_it_reads_a_workbook_that_uses_a_namespace_prefix(): void
    {
        /*
         | ⚠️ A REAL FILE FROM A REAL SHOP BROKE ON THIS, and it broke quietly.
         |
         | These two are the same document to any XML parser:
         |
         |     <worksheet xmlns="...main">      <sheetData><row>
         |     <x:worksheet xmlns:x="...main">  <x:sheetData><x:row>
         |
         | Excel writes the first; ClosedXML and several Python and .NET
         | writers write the second. SimpleXML's plain ->sheetData only ever
         | finds the first, so a prefixed workbook came back EMPTY -- no error,
         | no rows, just "that file has a header but no rows" about a file with
         | fifty products plainly visible in Excel.
         |
         | ⚠️ And the second half, which survived the first fix: after
         | children(NS) the element sits IN that namespace, so $cell['r'] looks
         | for `r` in it -- but `r` and `t` carry no namespace at all. Every
         | cell then reported column 0 and overwrote the last, leaving one
         | value per row. Fifty products became one column of leftovers.
         */
        $path = $this->prefixedWorkbook([
            ['name', 'sku', 'selling_price'],
            ['Basmati Rice 1 kg', 'GROC-001', '320'],
            ['Wheat Flour 5 kg', 'GROC-003', '720'],
        ]);

        $this->assertSame([
            ['name', 'sku', 'selling_price'],
            ['Basmati Rice 1 kg', 'GROC-001', '320'],
            ['Wheat Flour 5 kg', 'GROC-003', '720'],
        ], XlsxReader::rows($path));
    }

    public function test_a_supplier_sheet_with_its_own_column_names_still_imports(): void
    {
        /*
         | A price list comes from a supplier, an old POS or an accountant's
         | template. It says product_name, purchase_price, reorder_level --
         | each unmistakable, none of them our spelling. Refusing the file over
         | the word choice shows "The file needs a name column" to somebody
         | looking straight at a column of product names.
         */
        $this->setUpBusiness();

        $path = $this->prefixedWorkbook([
            ['sku', 'barcode', 'product_name', 'category', 'unit', 'purchase_price', 'selling_price', 'stock_quantity', 'reorder_level'],
            ['GROC-001', '2000000000015', 'Basmati Rice 1 kg', 'Rice & Flour', 'Pack', '280', '320', '22', '10'],
        ]);

        $this->actingAs($this->owner)
            ->post(route('app.products.import.store'), [
                'file' => new UploadedFile($path, 'supplier-list.xlsx', null, null, true),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $product = Product::query()->where('sku', 'GROC-001')->firstOrFail();

        $this->assertSame('Basmati Rice 1 kg', $product->name);
        $this->assertSame('320.00', (string) $product->selling_price);
        $this->assertSame('280.0000', (string) $product->cost_price);
        $this->assertSame('10.0000', (string) $product->alert_quantity);
        $this->assertSame('Rice & Flour', $product->category?->name);
    }

    public function test_a_stock_column_arrives_as_a_real_opening_movement(): void
    {
        // ⚠️ Not a number written onto `stocks`. The quantity has to have a
        // ledger line behind it, or pos:check-integrity is right to complain.
        $this->setUpBusiness();

        $path = $this->prefixedWorkbook([
            ['product_name', 'sku', 'selling_price', 'stock_quantity'],
            ['Basmati Rice 1 kg', 'GROC-001', '320', '22'],
        ]);

        $this->actingAs($this->owner)->post(route('app.products.import.store'), [
            'file' => new UploadedFile($path, 'list.xlsx', null, null, true),
        ])->assertRedirect();

        $product = Product::query()->where('sku', 'GROC-001')->firstOrFail();

        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $product->id,
            'type' => StockMovementType::Opening->value,
            'quantity' => 22,
        ]);
    }

    public function test_re_uploading_does_not_re_stock_the_shop(): void
    {
        /*
         | ⚠️ The dangerous one. Correcting a price and sending the sheet back
         | is the ordinary way to use this screen -- and if the stock column
         | were applied again, every re-upload would quietly add the whole
         | shelf a second time. Stock changes after day one are adjustments,
         | which carry a reason.
         */
        $this->setUpBusiness();

        $rows = [
            ['product_name', 'sku', 'selling_price', 'stock_quantity'],
            ['Basmati Rice 1 kg', 'GROC-001', '320', '22'],
        ];

        $this->actingAs($this->owner)->post(route('app.products.import.store'), [
            'file' => new UploadedFile($this->prefixedWorkbook($rows), 'a.xlsx', null, null, true),
        ])->assertRedirect();

        $rows[1][2] = '340';

        $this->actingAs($this->owner)->post(route('app.products.import.store'), [
            'file' => new UploadedFile($this->prefixedWorkbook($rows), 'b.xlsx', null, null, true),
        ])->assertRedirect();

        $product = Product::query()->where('sku', 'GROC-001')->firstOrFail();

        $this->assertSame('340.00', (string) $product->selling_price, 'The price correction landed.');
        $this->assertSame(1, StockMovement::query()->where('product_id', $product->id)->count(),
            'The shelf was counted in once, not twice.');
    }

    public function test_a_cell_with_mixed_formatting_comes_back_whole(): void
    {
        // "Surf **Excel** 1kg" is stored as three runs. A reader that takes the
        // first <t> imports a product called "Surf".
        $path = $this->runsWorkbook();

        $this->assertSame([['Surf Excel 1kg']], XlsxReader::rows($path));
    }

    public function test_a_file_that_is_not_a_workbook_is_refused_clearly(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'notxlsx');
        file_put_contents($path, "name,sku\nSugar,SUG\n");

        $this->assertFalse(XlsxReader::looksLikeXlsx($path));

        $this->expectException(\RuntimeException::class);
        XlsxReader::rows($path);
    }

    // ═══════════════════════════════════════════════════ through the screen

    public function test_a_shop_can_upload_its_excel_price_list(): void
    {
        $this->setUpBusiness();

        $path = $this->workbook([
            ['name', 'sku', 'category', 'brand', 'cost_price', 'selling_price'],
            ['Sugar 1kg', 'SUG-1KG', 'Grocery', '', '250', '285'],
            ['Cooking Oil 5L', 'OIL-5L', 'Grocery', 'Dalda', '2350', '2550'],
            ['Surf Excel 1kg', 'SRF-1KG', 'Detergents', 'Surf Excel', '560', '640'],
        ], shared: true);

        $this->actingAs($this->owner)
            ->post(route('app.products.import.store'), [
                'file' => new UploadedFile($path, 'price-list.xlsx', null, null, true),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(3, Product::query()->count());

        $oil = Product::query()->where('sku', 'OIL-5L')->firstOrFail();
        $this->assertSame('Cooking Oil 5L', $oil->name);
        $this->assertSame('2550.00', (string) $oil->selling_price);
        $this->assertSame('Dalda', $oil->brand?->name);

        // The row with a blank brand must not have inherited the next column.
        $sugar = Product::query()->where('sku', 'SUG-1KG')->firstOrFail();
        $this->assertNull($sugar->brand_id);
        $this->assertSame('285.00', (string) $sugar->selling_price);
    }

    public function test_re_uploading_a_corrected_sheet_updates_rather_than_duplicates(): void
    {
        // The whole point of bulk entry: fix the prices in Excel, send it back.
        $this->setUpBusiness();

        $first = $this->workbook([
            ['name', 'sku', 'selling_price'],
            ['Sugar 1kg', 'SUG-1KG', '285'],
        ], shared: true);

        $this->actingAs($this->owner)->post(route('app.products.import.store'), [
            'file' => new UploadedFile($first, 'list.xlsx', null, null, true),
        ])->assertRedirect();

        $corrected = $this->workbook([
            ['name', 'sku', 'selling_price'],
            ['Sugar 1kg', 'SUG-1KG', '300'],
        ], shared: true);

        $this->actingAs($this->owner)->post(route('app.products.import.store'), [
            'file' => new UploadedFile($corrected, 'list.xlsx', null, null, true),
        ])->assertRedirect();

        $this->assertSame(1, Product::query()->count());
        $this->assertSame('300.00', (string) Product::query()->firstOrFail()->selling_price);
    }

    public function test_the_format_is_decided_by_looking_inside_the_file(): void
    {
        /*
         | ⚠️ Deliberately against the SERVICE, not over HTTP. Laravel's `mimes`
         | rule sniffs real content on a real upload, so a renamed workbook is
         | refused at the door in production -- but the test harness trusts the
         | client mime type it is handed, so an HTTP test here would "pass"
         | while proving the opposite of what happens in the field. A test that
         | lies in the reassuring direction is worse than no test.
         |
         | What is worth pinning is the parser's own behaviour: it decides by
         | what is in the file, never by the name. A zip handed to fgetcsv
         | yields one row of binary and the message "the file needs a name
         | column" -- which sends a shop hunting for a column that is plainly
         | there in Excel.
         */
        $this->setUpBusiness();

        $path = $this->workbook([
            ['name', 'selling_price'],
            ['Sugar 1kg', '285'],
        ], shared: true);

        $result = app(ProductImportService::class)->import(
            new UploadedFile($path, 'price-list.csv', 'text/csv', null, true),
            canSetCost: true,
        );

        $this->assertSame([], $result['errors']);
        $this->assertSame(1, $result['created']);
    }

    public function test_a_file_with_only_a_name_column_imports_instead_of_crashing(): void
    {
        /*
         | ⚠️ A BUG THAT PREDATES ALL OF THIS, found while adding Excel.
         |
         | The screen says "Only name is required", and it means it -- a shop
         | typing its shelves into Excel writes names and prices and nothing
         | else. But the quota pass read $row['sku'] directly, so a file with no
         | sku COLUMN raised an undefined-index error: HTTP 500, a stack trace,
         | and no hint anywhere that the file was perfectly good.
         |
         | It bit CSV exactly the same way; the Excel work only happened to walk
         | into it first.
         */
        $this->setUpBusiness();

        $csv = tempnam(sys_get_temp_dir(), 'csv').'.csv';
        file_put_contents($csv, "name,selling_price\nSugar 1kg,285\nCooking Oil 5L,2550\n");

        $this->actingAs($this->owner)
            ->post(route('app.products.import.store'), [
                'file' => new UploadedFile($csv, 'list.csv', 'text/csv', null, true),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(2, Product::query()->count());

        // And the same file as a workbook, since that is how it arrived.
        $book = $this->workbook([
            ['name', 'selling_price'],
            ['Tea Pack 190g', '480'],
        ], shared: true);

        $this->actingAs($this->owner)
            ->post(route('app.products.import.store'), [
                'file' => new UploadedFile($book, 'list.xlsx', null, null, true),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(3, Product::query()->count());
    }

    public function test_csv_still_works_exactly_as_before(): void
    {
        // The change must not cost the format that already worked.
        $this->setUpBusiness();

        $path = tempnam(sys_get_temp_dir(), 'csv').'.csv';
        file_put_contents($path, "name,sku,selling_price\nSugar 1kg,SUG-1KG,285\n");

        $this->actingAs($this->owner)
            ->post(route('app.products.import.store'), [
                'file' => new UploadedFile($path, 'list.csv', 'text/csv', null, true),
            ])
            ->assertRedirect();

        $this->assertSame(1, Product::query()->count());
    }

    public function test_the_page_says_excel_is_accepted(): void
    {
        // A file picker filtered to .csv tells a shop with an .xlsx that we
        // cannot take it, whatever the server would have done.
        $this->setUpBusiness();

        $this->actingAs($this->owner)->get(route('app.products.import'))
            ->assertOk()
            ->assertSee('.xlsx', escape: false);
    }

    public function test_a_workbook_with_a_header_and_no_rows_says_so(): void
    {
        $this->setUpBusiness();

        $path = $this->workbook([['name', 'sku', 'selling_price']], shared: true);

        $this->actingAs($this->owner)
            ->post(route('app.products.import.store'), [
                'file' => new UploadedFile($path, 'empty.xlsx', null, null, true),
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(0, Product::query()->count());
    }

    // ═══════════════════════════════════════════════════════════ fixtures

    /**
     * A real .xlsx, written the way a spreadsheet program writes one.
     *
     * `shared: true` puts the text in a shared-strings table (Excel, Calc,
     * Google Sheets); `false` uses inline strings (our own exporter). Both
     * shapes are valid and the reader has to take either.
     *
     * ⚠️ Built by hand rather than with our exporter on purpose: a fixture made
     * by the code under test only proves the pair agree with each other.
     *
     * @param  list<list<string>>  $rows
     */
    protected function workbook(array $rows, bool $shared): string
    {
        $strings = [];

        if ($shared) {
            foreach ($rows as $row) {
                foreach ($row as $value) {
                    if ($value !== '' && ! is_numeric($value) && ! in_array($value, $strings, true)) {
                        $strings[] = $value;
                    }
                }
            }
        }

        $sheet = '';
        $line = 0;

        foreach ($rows as $row) {
            $line++;
            $cells = '';

            foreach ($row as $index => $value) {
                // A spreadsheet does not write a cell for an empty one. That
                // omission is exactly what the column-shift test is about.
                if ($value === '') {
                    continue;
                }

                $ref = $this->letter($index).$line;

                if (is_numeric($value)) {
                    $cells .= '<c r="'.$ref.'"><v>'.$value.'</v></c>';
                } elseif ($shared) {
                    $cells .= '<c r="'.$ref.'" t="s"><v>'.array_search($value, $strings, true).'</v></c>';
                } else {
                    $cells .= '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>';
                }
            }

            $sheet .= '<row r="'.$line.'">'.$cells.'</row>';
        }

        $parts = [
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<sheetData>'.$sheet.'</sheetData></worksheet>',
        ];

        if ($shared) {
            $items = implode('', array_map(
                fn (string $value) => '<si><t>'.htmlspecialchars($value, ENT_XML1).'</t></si>',
                $strings,
            ));

            $parts['xl/sharedStrings.xml'] = '<?xml version="1.0" encoding="UTF-8"?>'
                .'<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="'
                .count($strings).'" uniqueCount="'.count($strings).'">'.$items.'</sst>';
        }

        return $this->zip($parts);
    }

    /**
     * A workbook written with an `x:` namespace prefix, as several real
     * generators do — and as the shop's own file that exposed this did.
     *
     * @param  list<list<string>>  $rows
     */
    protected function prefixedWorkbook(array $rows): string
    {
        $sheet = '';
        $line = 0;

        foreach ($rows as $row) {
            $line++;
            $cells = '';

            foreach ($row as $index => $value) {
                if ($value === '') {
                    continue;
                }

                $cells .= '<x:c r="'.$this->letter($index).$line.'" s="2" t="str"><x:v>'
                    .htmlspecialchars($value, ENT_XML1).'</x:v></x:c>';
            }

            $sheet .= '<x:row r="'.$line.'" ht="14" customHeight="1">'.$cells.'</x:row>';
        }

        $path = tempnam(sys_get_temp_dir(), 'pfx').'.xlsx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="utf-8"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="utf-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');

        // Note the prefix, and r: declared on the sheet element rather than
        // at the root — exactly how the file that broke this was written.
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="utf-8"?>'
            .'<x:workbook xmlns:x="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<x:sheets><x:sheet name="Products" sheetId="1" r:id="R1" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"/>'
            .'</x:sheets></x:workbook>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="utf-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="R1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="/xl/worksheets/sheet1.xml"/>'
            .'</Relationships>');

        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="utf-8"?>'
            .'<x:worksheet xmlns:x="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<x:sheetData>'.$sheet.'</x:sheetData></x:worksheet>');

        $zip->close();

        return $path;
    }

    /** A sheet whose only cell is split into formatting runs. */
    protected function runsWorkbook(): string
    {
        return $this->zip([
            'xl/sharedStrings.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                .'<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<si><r><t xml:space="preserve">Surf </t></r><r><t>Excel</t></r><r><t xml:space="preserve"> 1kg</t></r></si>'
                .'</sst>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<sheetData><row r="1"><c r="A1" t="s"><v>0</v></c></row></sheetData></worksheet>',
        ]);
    }

    /** @param array<string, string> $extra */
    protected function zip(array $extra): string
    {
        $path = tempnam(sys_get_temp_dir(), 'book').'.xlsx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>');

        foreach ($extra as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        return $path;
    }

    protected function letter(int $index): string
    {
        $letters = '';

        for ($i = $index + 1; $i > 0; $i = intdiv($i - 1, 26)) {
            $letters = chr(65 + (($i - 1) % 26)).$letters;
        }

        return $letters;
    }
}

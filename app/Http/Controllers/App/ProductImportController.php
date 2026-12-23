<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Services\ProductImportService;
use App\Support\PermissionRegistry;
use App\Support\XlsxWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Bulk import and export of the catalogue (#150, #151).
 *
 * Exports STREAM. Building the whole CSV in memory first would work fine on the
 * demo data and fall over on the tenant who actually needs it, which is the
 * worst possible time to find out.
 */
class ProductImportController extends Controller
{
    public function __construct(protected ProductImportService $import) {}

    public function index(): View
    {
        return view('app.products.import', [
            'columns' => ProductImportService::COLUMNS,
        ]);
    }

    /**
     * Download the catalogue as a workbook (#151).
     *
     * ⚠️ xlsx, not CSV, and the two are not interchangeable here. An export is
     * meant to be edited and sent straight back, so it has to come back in the
     * format the import takes. It also has to survive Urdu product names, and
     * a CSV opened by double-clicking in Excel is read as the machine's ANSI
     * codepage -- which turns those names into rubbish before the shop has
     * typed anything.
     */
    public function export(Request $request): BinaryFileResponse
    {
        // Cost is a permission, in a file exactly as on a screen (#52).
        $includeCost = $request->user()->can(PermissionRegistry::PRODUCTS_VIEW_COST);

        return XlsxWriter::download(
            'products-'.now()->format('Y-m-d').'.xlsx',
            iterator_to_array($this->import->exportRows($includeCost), false),
        );
    }

    /** A sheet with the headers and one filled-in example row to copy. */
    public function template(): BinaryFileResponse
    {
        return XlsxWriter::download('product-import-example.xlsx', $this->import->templateRows());
    }

    /** Upload and apply (#150). */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            /*
             | ⚠️ `extensions`, NOT `mimes`, and that difference is the bug.
             |
             | `mimes:xlsx` asks PHP to guess the type from the bytes. An xlsx
             | IS a zip, and fileinfo quite often answers `application/zip` --
             | so a perfectly good Excel file from a real shop was refused with
             | "Upload a CSV file", which reads as the software not working.
             |
             | `extensions` checks the name, and the CONTENT is then checked
             | where it can actually be judged: ProductImportService opens the
             | zip and looks for xl/workbook.xml. A file that is not a workbook
             | fails there with a sentence that says so.
             */
            'file' => ['required', 'file', 'extensions:xlsx,csv,txt', 'max:5120'],
        ], [
            'file.extensions' => 'Upload an Excel file (.xlsx). A .csv still works if you have one.',
            'file.max' => 'That file is larger than 5 MB — split it up.',
        ]);

        $result = $this->import->import(
            $request->file('file'),
            $request->user()->can(PermissionRegistry::PRODUCTS_VIEW_COST),
        );

        if ($result['errors'] !== []) {
            return back()
                ->with('error', 'Nothing was imported — the file has problems.')
                ->with('import_errors', $result['errors']);
        }

        return redirect()
            ->route('app.products.index')
            ->with('success', sprintf(
                'Import finished: %d created, %d updated.',
                $result['created'],
                $result['updated'],
            ));
    }

    /**
     * @param  iterable<int, list<string>>  $rows
     */
}

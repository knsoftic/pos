<?php

namespace App\Http\Controllers\App;

use App\Enums\StockMovementType;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\Stock;
use App\Services\AuditService;
use App\Services\InventoryService;
use App\Support\BranchContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Stock take — walk the shelves, type what is really there, and the system
 * corrects itself (#30).
 *
 * ⚠️ Sold on Professional as "Stock Take", with a permission and a movement
 * type both ready — and no screen. A feature sweep in the browser found it.
 *
 * HOW A COUNT BECOMES A CORRECTION. Every difference is posted as a
 * `stock_take` movement through InventoryService — the same ledger every sale
 * and purchase goes through — so the count is in the stock ledger forever,
 * with who counted, when, and by how much it was out. Nothing is overwritten.
 *
 * ⚠️ THE ONE SUBTLE RULE. A count is compared with what the system said WHEN
 * THE SHEET WAS OPENED, not with what it says when the sheet is saved. The
 * till keeps selling while somebody counts. If a Cola sells between the
 * shelf being counted and the sheet being saved, comparing with the live
 * figure would "find" it missing and post a loss that never happened —
 * and erase the sale from the stock in the process. The sheet carries the
 * figure it showed, and only the gap between that and the count is posted.
 */
class StockCountController extends Controller
{
    public function __construct(
        protected InventoryService $inventory,
        protected BranchContext $branches,
        protected AuditService $audit,
    ) {}

    public function create(Request $request): View
    {
        $branchOptions = Branch::query()->accessible()->ordered()->get(['id', 'name']);

        $branchId = (int) ($request->query('branch') ?: ($request->user()->branch_id ?: $branchOptions->first()?->id));
        abort_unless($branchOptions->contains('id', $branchId), 403, 'That branch is outside your access.');

        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'category' => (string) $request->query('category', ''),
        ];

        $products = Product::query()
            ->where('track_inventory', true)
            ->where('is_active', true)
            ->with(['variants:id,product_id,name,sku', 'unit:id,short_name'])
            ->when($filters['search'] !== '', fn (Builder $q) => $q->search($filters['search']))
            ->when($filters['category'] !== '', fn (Builder $q) => $q->where('category_id', (int) $filters['category']))
            ->orderBy('name')
            ->paginate(50)
            ->withQueryString();

        // What the system thinks is on this branch's shelves, for this page.
        $onBook = Stock::query()
            ->where('branch_id', $branchId)
            ->whereIn('product_id', $products->getCollection()->pluck('id'))
            ->get(['product_id', 'product_variant_id', 'quantity'])
            ->mapWithKeys(fn (Stock $s) => [$s->product_id.':'.($s->product_variant_id ?? '') => (float) $s->quantity]);

        $rows = [];

        foreach ($products as $product) {
            if (! $product->tracksStock()) {
                continue;
            }

            // A product with variants keeps its stock per variant — so it is
            // counted per variant: "Shirt, M" and "Shirt, L" are different
            // piles on the shelf.
            $shelves = $product->variants->isNotEmpty()
                ? $product->variants->map(fn ($v) => [$v->id, $product->name.' — '.$v->name, $v->sku])
                : collect([[null, $product->name, $product->sku]]);

            foreach ($shelves as [$variantId, $label, $sku]) {
                $rows[] = [
                    'product_id' => $product->id,
                    'variant_id' => $variantId,
                    'label' => $label,
                    'sku' => $sku,
                    'unit' => $product->unit?->short_name,
                    'expected' => $onBook[$product->id.':'.($variantId ?? '')] ?? 0.0,
                ];
            }
        }

        return view('app.inventory.count', [
            'rows' => $rows,
            'products' => $products,
            'filters' => $filters,
            'branchId' => $branchId,
            'branchOptions' => $branchOptions,
            'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer'],
            'notes' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'max:2000'],
            'lines.*.product_id' => ['required', 'integer'],
            'lines.*.variant_id' => ['nullable', 'integer'],
            'lines.*.expected' => ['required', 'numeric'],
            // Blank means "not counted" — skipped, never read as zero. A
            // shelf nobody looked at must not be written off.
            'lines.*.counted' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);

        $branchId = (int) $validated['branch_id'];
        abort_unless($this->branches->allows($branchId), 403, 'That branch is outside your access.');

        $counted = collect($validated['lines'])
            ->filter(fn (array $line) => isset($line['counted']) && $line['counted'] !== '');

        if ($counted->isEmpty()) {
            return back()->withInput()->with('error', 'Nothing was counted — type the number on the shelf beside at least one product.');
        }

        $summary = DB::transaction(function () use ($counted, $branchId, $validated): array {
            $summary = ['counted' => 0, 'matched' => 0, 'over' => 0.0, 'short' => 0.0, 'lines' => 0];

            foreach ($counted as $line) {
                $summary['counted']++;

                $difference = round((float) $line['counted'] - (float) $line['expected'], 4);

                if (abs($difference) < 0.00005) {
                    $summary['matched']++;

                    continue;
                }

                $this->inventory->createMovement([
                    'product' => (int) $line['product_id'],
                    'variant_id' => isset($line['variant_id']) ? (int) $line['variant_id'] : null,
                    'branch_id' => $branchId,
                    'type' => StockMovementType::StockTake,
                    'quantity' => $difference,
                    'reason' => 'Stock count',
                    'notes' => $validated['notes'] ?? null,
                ]);

                $summary['lines']++;
                $difference > 0 ? $summary['over'] += $difference : $summary['short'] += abs($difference);
            }

            return $summary;
        });

        $branch = Branch::query()->find($branchId);

        $this->audit->log(
            'inventory.stock_counted',
            $branch,
            sprintf(
                'Stock count at %s: %d counted, %d matched, %d corrected (%s short, %s over).',
                $branch?->name ?? 'branch',
                $summary['counted'],
                $summary['matched'],
                $summary['lines'],
                $this->qty($summary['short']),
                $this->qty($summary['over']),
            ),
            $summary,
        );

        $message = $summary['lines'] === 0
            ? sprintf('All %d counted exactly as the system expected. Nothing to correct.', $summary['counted'])
            : sprintf(
                '%d counted, %d matched. %d corrected in the stock ledger — %s units short, %s units over.',
                $summary['counted'],
                $summary['matched'],
                $summary['lines'],
                $this->qty($summary['short']),
                $this->qty($summary['over']),
            );

        return redirect()
            ->route('app.inventory.count', array_filter(['branch' => $branchId] + $request->only('search', 'category', 'page')))
            ->with($summary['short'] > 0 ? 'error' : 'success', $message);
    }

    protected function qty(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ','), '0'), '.') ?: '0';
    }
}

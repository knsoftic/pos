<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\ProductBulkService;
use App\Support\PermissionRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Bulk actions on the product list: tick rows (or "all N matching"), then
 * delete, activate / deactivate, or edit them together.
 *
 * Gated like the single actions (routes): deleting needs `products.delete`,
 * everything else `products.update`. Cost is still a permission (#52): someone
 * who cannot see cost prices cannot move them in bulk either.
 */
class ProductBulkController extends Controller
{
    public function __construct(protected ProductBulkService $bulk) {}

    public function delete(Request $request): RedirectResponse
    {
        $result = $this->bulk->delete($this->selection($request));

        $message = sprintf('%s deleted.', $this->count($result['deleted']));

        if ($result['kept'] > 0) {
            $message .= sprintf(' %s kept: they have history. Deactivate them instead.', $this->count($result['kept']));
        }

        // Not the same page: the rows that were on it are gone.
        return $this->back($request, keepPage: false)->with($result['deleted'] > 0 ? 'success' : 'error', $message);
    }

    public function status(Request $request): RedirectResponse
    {
        $request->validate(['active' => ['required', 'boolean']]);

        $active = $request->boolean('active');
        $changed = $this->bulk->setActive($this->selection($request), $active);

        return $this->back($request)->with('success', sprintf(
            '%s %s.',
            $this->count($changed),
            $active ? 'activated' : 'deactivated',
        ));
    }

    public function update(Request $request): RedirectResponse
    {
        $priceRule = ['nullable', 'array'];
        $modeRule = ['nullable', Rule::in(ProductBulkService::PRICE_MODES)];

        $request->validate([
            'category_id' => ['nullable', 'string', 'max:20'],
            'brand_id' => ['nullable', 'string', 'max:20'],
            'unit_id' => ['nullable', 'string', 'max:20'],
            'selling_price' => $priceRule,
            'selling_price.mode' => $modeRule,
            'selling_price.value' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'cost_price' => $priceRule,
            'cost_price.mode' => $modeRule,
            'cost_price.value' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'alert_quantity' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'track_inventory' => ['nullable', Rule::in(['', 'yes', 'no'])],
            'is_active' => ['nullable', Rule::in(['', 'active', 'inactive'])],
        ]);

        $changes = $this->changes($request);

        if ($changes === []) {
            return $this->back($request)->with('error', 'Nothing to change: choose at least one new value.');
        }

        try {
            $changed = $this->bulk->update($this->selection($request), $changes);
        } catch (InvalidArgumentException $e) {
            return $this->back($request)->with('error', $e->getMessage());
        }

        return $this->back($request)->with('success', sprintf('%s updated.', $this->count($changed)));
    }

    /**
     * The form's "keep as is" is an empty value; "none" clears a list field.
     *
     * @return array<string, mixed>
     */
    protected function changes(Request $request): array
    {
        $changes = [];

        foreach (['category_id', 'brand_id', 'unit_id'] as $field) {
            $value = (string) $request->input($field, '');

            if ($value === 'none') {
                $changes[$field] = null;
            } elseif ($value !== '') {
                $changes[$field] = (int) $value;
            }
        }

        $prices = ['selling_price'];

        if ($request->user()->can(PermissionRegistry::PRODUCTS_VIEW_COST)) {
            $prices[] = 'cost_price';
        }

        foreach ($prices as $field) {
            $mode = (string) $request->input("{$field}.mode", '');
            $value = $request->input("{$field}.value");

            if ($mode === '') {
                continue;
            }

            if ($value === null || $value === '') {
                throw ValidationException::withMessages([
                    "{$field}.value" => 'Enter the amount for the '.str_replace('_', ' ', $field).' change.',
                ]);
            }

            $changes[$field] = ['mode' => $mode, 'value' => (float) $value];
        }

        foreach (['tax_rate', 'alert_quantity'] as $field) {
            $value = $request->input($field);

            if ($value !== null && $value !== '') {
                $changes[$field] = (float) $value;
            }
        }

        if (in_array($request->input('track_inventory'), ['yes', 'no'], true)) {
            $changes['track_inventory'] = $request->input('track_inventory') === 'yes';
        }

        if (in_array($request->input('is_active'), ['active', 'inactive'], true)) {
            $changes['is_active'] = $request->input('is_active') === 'active';
        }

        return $changes;
    }

    /**
     * The ticked rows, or every product the list's filters match.
     *
     * @throws ValidationException
     */
    protected function selection(Request $request): Builder
    {
        $request->validate([
            'ids' => ['nullable', 'array', 'max:5000'],
            'ids.*' => ['integer'],
            'all_matching' => ['nullable', 'boolean'],
        ]);

        if ($request->boolean('all_matching')) {
            return Product::query()->matching($this->filters($request));
        }

        $ids = array_values(array_unique(array_map('intval', (array) $request->input('ids', []))));

        if ($ids === []) {
            throw ValidationException::withMessages(['ids' => 'Tick at least one product first.']);
        }

        return Product::query()->whereIn('id', $ids);
    }

    /** @return array<string, string> */
    protected function filters(Request $request): array
    {
        return collect(['search', 'category', 'brand', 'type', 'status'])
            ->mapWithKeys(fn ($key) => [$key => trim((string) $request->input("filter.{$key}", ''))])
            ->all();
    }

    /** Back to the same list: same filters, same page. */
    protected function back(Request $request, bool $keepPage = true): RedirectResponse
    {
        $query = array_filter([
            ...$this->filters($request),
            'per_page' => (string) $request->input('per_page', ''),
            'page' => $keepPage ? (string) $request->input('page', '') : '',
        ], fn ($v) => $v !== '');

        return redirect()->route('app.products.index', $query);
    }

    protected function count(int $n): string
    {
        return number_format($n).' '.Str::plural('product', $n);
    }
}

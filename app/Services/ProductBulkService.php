<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Many products at once: delete, activate / deactivate, and one edit applied to
 * every selected row (a pharmacy that imported 2,500 medicines does not fix
 * their category one form at a time).
 *
 * ================= WHAT THIS DELIBERATELY DOES NOT DO =================
 * It never writes products with one UPDATE ... WHERE id IN (...). Each product
 * goes through the same path a single edit takes: the single-product delete
 * (which refuses a product with history and keeps its picture until the row is
 * really gone), and an audit entry per product saying what changed from what.
 * "Prices went up 10%" on 300 rows must still let the owner open ONE product and
 * see its old price. Slower than one query; the shop's history is worth it.
 *
 * Every caller hands in a query that is already the selection. The tenant scope
 * on Product does the rest: an id from another shop simply matches nothing.
 */
class ProductBulkService
{
    /** How a price can change. `set` is a price; the others move it. */
    public const PRICE_MODES = ['set', 'increase_percent', 'decrease_percent', 'increase_amount', 'decrease_amount'];

    public function __construct(
        protected ProductService $products,
        protected AuditService $audit,
    ) {}

    /**
     * @return array{deleted: int, kept: int}  kept = had history, so not deleted
     */
    public function delete(Builder $selection): array
    {
        $deleted = 0;
        $kept = 0;

        // chunkById, not chunk: rows leave the selection as they are deleted, and
        // offset paging would then skip every other page.
        $selection->clone()->with('variants')->chunkById(200, function ($chunk) use (&$deleted, &$kept): void {
            foreach ($chunk as $product) {
                $this->products->delete($product) ? $deleted++ : $kept++;
            }
        });

        return ['deleted' => $deleted, 'kept' => $kept];
    }

    /** @return int  how many actually changed (already-active ones are left alone) */
    public function setActive(Builder $selection, bool $active): int
    {
        $changed = 0;

        $selection->clone()->where('is_active', '!=', $active)->chunkById(200, function ($chunk) use ($active, &$changed): void {
            foreach ($chunk as $product) {
                $this->products->setActive($product, $active);
                $changed++;
            }
        });

        return $changed;
    }

    /**
     * Apply one set of changes to every selected product.
     *
     * Only the keys PRESENT in $changes are touched; everything else on each
     * product stays exactly as it was.
     *
     *   category_id / brand_id / unit_id   int, or null to clear
     *   selling_price / cost_price         ['mode' => one of PRICE_MODES, 'value' => float]
     *   tax_rate / alert_quantity          float, or null to clear
     *   track_inventory / is_active        bool
     *
     * A variable product's prices live on its variants, so a price change is
     * applied to each variant instead (and a service still never tracks stock).
     *
     * @param  array<string, mixed>  $changes
     * @return int  products that actually changed
     *
     * @throws InvalidArgumentException
     */
    public function update(Builder $selection, array $changes): int
    {
        $changes = $this->validated($changes);

        if ($changes === []) {
            return 0;
        }

        $changed = 0;

        DB::transaction(function () use ($selection, $changes, &$changed): void {
            $selection->clone()->with('variants')->chunkById(200, function ($chunk) use ($changes, &$changed): void {
                foreach ($chunk as $product) {
                    if ($this->apply($product, $changes)) {
                        $changed++;
                    }
                }
            });
        });

        return $changed;
    }

    /** @param  array<string, mixed>  $changes */
    protected function apply(Product $product, array $changes): bool
    {
        foreach (['category_id', 'brand_id', 'unit_id', 'tax_rate', 'alert_quantity', 'is_active'] as $field) {
            if (array_key_exists($field, $changes)) {
                $product->{$field} = $changes[$field];
            }
        }

        if (array_key_exists('track_inventory', $changes)) {
            // The type decides, not the form: a service never carries stock.
            $product->track_inventory = $product->type->tracksStock() && $changes['track_inventory'];
        }

        $variantChanges = [];

        foreach (['selling_price', 'cost_price'] as $field) {
            if (! isset($changes[$field])) {
                continue;
            }

            if ($product->hasVariants()) {
                foreach ($product->variants as $variant) {
                    $old = (float) $variant->{$field};
                    $new = $this->movePrice($old, $changes[$field]);

                    if (abs($new - $old) >= 0.005) {
                        $variant->{$field} = $new;
                        $variantChanges[$variant->name][$field] = [$old, $new];
                    }
                }
            } else {
                $product->{$field} = $this->movePrice((float) $product->{$field}, $changes[$field]);
            }
        }

        $after = array_diff_key($product->getDirty(), array_flip(['updated_at']));

        if ($after === [] && $variantChanges === []) {
            return false;
        }

        $before = [];

        foreach (array_keys($after) as $field) {
            $before[$field] = $product->getRawOriginal($field);
        }

        foreach ($variantChanges as $name => $fields) {
            foreach ($fields as $field => [$old, $new]) {
                $before["{$name} {$field}"] = $old;
                $after["{$name} {$field}"] = $new;
            }
        }

        $product->save();

        foreach ($product->variants as $variant) {
            if ($variant->isDirty()) {
                $variant->save();
            }
        }

        $this->audit->log('product.updated', $product, "Product \"{$product->name}\" updated (bulk edit).", [
            'sku' => $product->sku,
            'bulk' => true,
            'before' => $before,
            'after' => $after,
        ]);

        return true;
    }

    /** @param  array{mode: string, value: float}  $change */
    protected function movePrice(float $price, array $change): float
    {
        $value = $change['value'];

        $new = match ($change['mode']) {
            'set' => $value,
            'increase_percent' => $price * (1 + $value / 100),
            'decrease_percent' => $price * (1 - $value / 100),
            'increase_amount' => $price + $value,
            'decrease_amount' => $price - $value,
        };

        // Never below zero: "less Rs 50" on a Rs 30 item is free, not negative.
        return round(max(0, $new), 2);
    }

    /**
     * Check what the controller passed: ids belong to THIS shop, price modes
     * are known, numbers are not negative.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    protected function validated(array $changes): array
    {
        $clean = [];

        foreach (['category_id' => Category::class, 'brand_id' => Brand::class, 'unit_id' => Unit::class] as $field => $model) {
            if (! array_key_exists($field, $changes)) {
                continue;
            }

            $id = $changes[$field];

            if ($id !== null && $model::find((int) $id) === null) {
                // The tenant scope hides other shops' rows, so this is also the
                // "that category is not yours" answer.
                throw new InvalidArgumentException('That '.str_replace('_id', '', $field).' does not exist in this business.');
            }

            $clean[$field] = $id === null ? null : (int) $id;
        }

        foreach (['selling_price', 'cost_price'] as $field) {
            if (! isset($changes[$field])) {
                continue;
            }

            $mode = (string) ($changes[$field]['mode'] ?? '');
            $value = $changes[$field]['value'] ?? null;

            if (! in_array($mode, self::PRICE_MODES, true) || ! is_numeric($value) || (float) $value < 0) {
                throw new InvalidArgumentException('Give a price change and an amount of 0 or more.');
            }

            if ($mode === 'decrease_percent' && (float) $value > 100) {
                throw new InvalidArgumentException('A price cannot come down by more than 100%.');
            }

            $clean[$field] = ['mode' => $mode, 'value' => (float) $value];
        }

        foreach (['tax_rate', 'alert_quantity'] as $field) {
            if (array_key_exists($field, $changes)) {
                $value = $changes[$field];
                $clean[$field] = ($value === null || $value === '') ? null : max(0, (float) $value);
            }
        }

        foreach (['track_inventory', 'is_active'] as $field) {
            if (array_key_exists($field, $changes)) {
                $clean[$field] = (bool) $changes[$field];
            }
        }

        return $clean;
    }
}

<x-layouts.app title="Products">

    @php
        $canUpdate = auth()->user()->can(\App\Support\PermissionRegistry::PRODUCTS_UPDATE);
        $canDelete = auth()->user()->can(\App\Support\PermissionRegistry::PRODUCTS_DELETE);
        $canBulk = ($canUpdate || $canDelete) && $products->total() > 0;
        $columns = ($canSeeCost ? 8 : 6) + ($canBulk ? 1 : 0);
        $priceModes = [
            'set' => 'Set to (Rs)',
            'increase_percent' => 'Increase by %',
            'decrease_percent' => 'Decrease by %',
            'increase_amount' => 'Increase by Rs',
            'decrease_amount' => 'Decrease by Rs',
        ];
    @endphp

    <x-flash />
    @include('app.catalog-tabs')

    <div class="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div class="card p-5 lg:col-span-2">
            <form method="GET" action="{{ route('app.products.index') }}" class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <div class="sm:col-span-2 lg:col-span-3">
                    <label for="search" class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-300">Search</label>
                    <input id="search" name="search" type="search" value="{{ $filters['search'] }}"
                           placeholder="Name, SKU or barcode — variants too" class="input" />
                </div>

                <div>
                    <label for="category" class="mb-1.5 block text-xs font-medium text-slate-500 dark:text-slate-400">Category</label>
                    <select id="category" name="category" class="input">
                        <option value="">Any</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}" @selected($filters['category'] === (string) $category->id)>
                                {{ $category->name }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="brand" class="mb-1.5 block text-xs font-medium text-slate-500 dark:text-slate-400">Brand</label>
                    <select id="brand" name="brand" class="input">
                        <option value="">Any</option>
                        @foreach ($brands as $brand)
                            <option value="{{ $brand->id }}" @selected($filters['brand'] === (string) $brand->id)>{{ $brand->name }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="status" class="mb-1.5 block text-xs font-medium text-slate-500 dark:text-slate-400">Status</label>
                    <select id="status" name="status" class="input">
                        <option value="">Any</option>
                        <option value="active" @selected($filters['status'] === 'active')>Active</option>
                        <option value="inactive" @selected($filters['status'] === 'inactive')>Inactive</option>
                    </select>
                </div>

                <div class="sm:col-span-2 lg:col-span-3 flex items-center gap-2">
                    <button type="submit" class="btn btn-secondary">
                        <x-icon name="filter" class="h-4 w-4" /> Apply
                    </button>
                    @if (array_filter($filters))
                        <a href="{{ route('app.products.index') }}" class="btn btn-ghost">Clear</a>
                    @endif
                </div>
            </form>
        </div>

        <div class="card p-5">
            <x-meter :meter="$meter" />
            @can(\App\Support\PermissionRegistry::PRODUCTS_CREATE)
                <a href="{{ route('app.products.create') }}" class="btn btn-primary mt-4 w-full">
                    <x-icon name="plus" class="h-4 w-4" /> New product
                </a>
            @endcan
            @unless ($canSeeCost)
                <p class="mt-3 text-xs text-slate-400">Cost prices are hidden for your role.</p>
            @endunless
        </div>
    </div>

    <div class="card overflow-hidden">
        @if ($canBulk)
            <x-bulk-select />

            {{-- ------------------------------------------------ bulk action bar --}}
            <div data-bulk-bar data-bulk-total="{{ $products->total() }}"
                 class="hidden border-b border-brand-100 bg-brand-50/70 px-5 py-3 dark:border-brand-500/20 dark:bg-brand-500/10">
                <div class="flex flex-wrap items-center gap-2">
                    <p class="mr-auto text-sm text-slate-700 dark:text-slate-200">
                        <span class="font-semibold" data-bulk-count>0</span> selected
                        <button type="button" data-bulk-all
                                class="hidden ml-2 font-medium text-brand-600 hover:underline dark:text-brand-400">
                            Select all {{ number_format($products->total()) }} matching
                        </button>
                        <button type="button" data-bulk-clear class="ml-2 text-slate-500 hover:underline dark:text-slate-400">Clear</button>
                    </p>

                    @if ($canUpdate)
                        <button type="button" class="btn btn-secondary" data-bulk-toggle="#bulk-edit">
                            <x-icon name="pencil" class="h-4 w-4" /> Bulk edit
                        </button>
                        <form method="POST" action="{{ route('app.products.bulk.status') }}" data-bulk-form>
                            @include('app.products._bulk-context')
                            <input type="hidden" name="active" value="1">
                            <button type="submit" class="btn btn-secondary">
                                <x-icon name="check-circle" class="h-4 w-4" /> Activate
                            </button>
                        </form>
                        <form method="POST" action="{{ route('app.products.bulk.status') }}" data-bulk-form>
                            @include('app.products._bulk-context')
                            <input type="hidden" name="active" value="0">
                            <button type="submit" class="btn btn-secondary">
                                <x-icon name="ban" class="h-4 w-4" /> Deactivate
                            </button>
                        </form>
                    @endif

                    @if ($canDelete)
                        <form method="POST" action="{{ route('app.products.bulk.delete') }}" data-bulk-form
                              data-bulk-confirm="Delete :count product(s)?"
                              data-confirm-body="They leave the catalogue and the till. Past sales and purchases keep their lines."
                              data-confirm-label="Yes, delete">
                            @include('app.products._bulk-context')
                            <button type="submit" class="btn btn-danger">
                                <x-icon name="trash" class="h-4 w-4" /> Bulk delete
                            </button>
                        </form>
                    @endif
                </div>

                @if ($canUpdate)
                    {{-- ---------------------------------------------- bulk edit --}}
                    <form id="bulk-edit" method="POST" action="{{ route('app.products.bulk.update') }}" data-bulk-form
                          data-bulk-confirm="Change :count product(s)?" data-confirm-danger="0"
                          data-confirm-body="Only the fields you filled in change. Every product keeps a record of its old values."
                          data-confirm-label="Yes, apply"
                          class="hidden mt-3 rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900">
                        @include('app.products._bulk-context')

                        <p class="mb-3 text-sm text-slate-500 dark:text-slate-400">
                            Fill in only what should change for the <span class="font-semibold" data-bulk-count>0</span> selected. Empty means "keep as is".
                        </p>

                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            @foreach ([['category_id', 'Category', $categories], ['brand_id', 'Brand', $brands]] as [$field, $label, $options])
                                <div>
                                    <label for="bulk-{{ $field }}" class="mb-1.5 block text-xs font-medium text-slate-500 dark:text-slate-400">{{ $label }}</label>
                                    <select id="bulk-{{ $field }}" name="{{ $field }}" class="input">
                                        <option value="">Keep as is</option>
                                        <option value="none">— None —</option>
                                        @foreach ($options as $option)
                                            <option value="{{ $option->id }}">{{ $option->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endforeach

                            <div>
                                <label for="bulk-unit_id" class="mb-1.5 block text-xs font-medium text-slate-500 dark:text-slate-400">Unit</label>
                                <select id="bulk-unit_id" name="unit_id" class="input">
                                    <option value="">Keep as is</option>
                                    <option value="none">— None —</option>
                                    @foreach ($units as $unit)
                                        <option value="{{ $unit->id }}">{{ $unit->name }} ({{ $unit->short_name }})</option>
                                    @endforeach
                                </select>
                            </div>

                            <div>
                                <label for="bulk-is_active" class="mb-1.5 block text-xs font-medium text-slate-500 dark:text-slate-400">Status</label>
                                <select id="bulk-is_active" name="is_active" class="input">
                                    <option value="">Keep as is</option>
                                    <option value="active">Active</option>
                                    <option value="inactive">Inactive</option>
                                </select>
                            </div>

                            @foreach (array_filter(['selling_price' => 'Selling price', 'cost_price' => $canSeeCost ? 'Cost price' : null]) as $field => $label)
                                <div class="sm:col-span-2">
                                    <span class="mb-1.5 block text-xs font-medium text-slate-500 dark:text-slate-400">{{ $label }}</span>
                                    <div class="flex gap-2">
                                        <select name="{{ $field }}[mode]" class="input" aria-label="{{ $label }}: how to change">
                                            <option value="">Keep as is</option>
                                            @foreach ($priceModes as $mode => $modeLabel)
                                                <option value="{{ $mode }}">{{ $modeLabel }}</option>
                                            @endforeach
                                        </select>
                                        <input name="{{ $field }}[value]" type="number" step="0.01" min="0" class="input w-32"
                                               placeholder="Amount" aria-label="{{ $label }}: amount">
                                    </div>
                                </div>
                            @endforeach

                            <div>
                                <label for="bulk-tax_rate" class="mb-1.5 block text-xs font-medium text-slate-500 dark:text-slate-400">Tax rate %</label>
                                <input id="bulk-tax_rate" name="tax_rate" type="number" step="0.01" min="0" max="100" class="input" placeholder="Keep as is">
                            </div>

                            <div>
                                <label for="bulk-alert_quantity" class="mb-1.5 block text-xs font-medium text-slate-500 dark:text-slate-400">Low-stock alert at</label>
                                <input id="bulk-alert_quantity" name="alert_quantity" type="number" step="0.01" min="0" class="input" placeholder="Keep as is">
                            </div>

                            <div>
                                <label for="bulk-track_inventory" class="mb-1.5 block text-xs font-medium text-slate-500 dark:text-slate-400">Track stock</label>
                                <select id="bulk-track_inventory" name="track_inventory" class="input">
                                    <option value="">Keep as is</option>
                                    <option value="yes">Yes</option>
                                    <option value="no">No</option>
                                </select>
                            </div>
                        </div>

                        <div class="mt-4 flex items-center justify-end gap-2">
                            <button type="button" class="btn btn-ghost" data-bulk-toggle="#bulk-edit">Cancel</button>
                            <button type="submit" class="btn btn-primary">
                                <x-icon name="check" class="h-4 w-4" /> Apply to <span data-bulk-count>0</span>
                            </button>
                        </div>
                    </form>
                @endif
            </div>
        @endif

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="text-xs uppercase tracking-wide text-slate-400">
                    <tr class="border-b border-slate-100 dark:border-slate-800">
                        @if ($canBulk)
                            <th class="w-10 py-3 pl-5 pr-0">
                                <input type="checkbox" data-bulk-page aria-label="Select every product on this page"
                                       class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500 dark:border-slate-600">
                            </th>
                        @endif
                        <th class="px-5 py-3 font-medium">Product</th>
                        <th class="px-5 py-3 font-medium">Filed under</th>
                        <th class="px-5 py-3 font-medium">Type</th>
                        @if ($canSeeCost)
                            <th class="px-5 py-3 text-right font-medium">Cost</th>
                        @endif
                        <th class="px-5 py-3 text-right font-medium">Price</th>
                        @if ($canSeeCost)
                            <th class="px-5 py-3 text-right font-medium">Margin</th>
                        @endif
                        <th class="px-5 py-3 font-medium">Status</th>
                        <th class="px-5 py-3 text-right font-medium">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    @forelse ($products as $product)
                        @php $range = $product->priceRange(); @endphp
                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50">
                            @if ($canBulk)
                                <td class="w-10 py-3 pl-5 pr-0">
                                    <input type="checkbox" data-bulk-item value="{{ $product->id }}" aria-label="Select {{ $product->name }}"
                                           class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500 dark:border-slate-600">
                                </td>
                            @endif
                            <td class="px-5 py-3">
                                <div class="flex items-center gap-3">
                                    {{-- Thumbnail, or the placeholder every
                                         product without a picture shares (#149). --}}
                                    <span class="flex h-9 w-9 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-slate-100 text-slate-400 dark:bg-slate-800">
                                        @if ($product->image_path)
                                            <img src="{{ Storage::disk(config('uploads.products.disk'))->url($product->image_path) }}"
                                                 alt="" loading="lazy" class="h-full w-full object-cover" />
                                        @else
                                            <x-icon name="products" class="h-4 w-4" />
                                        @endif
                                    </span>
                                    <div class="min-w-0">
                                        <p class="truncate font-medium text-slate-900 dark:text-white">{{ $product->name }}</p>
                                        <p class="truncate text-xs text-slate-400">
                                            {{ $product->sku }}{{ $product->barcode ? ' · '.$product->barcode : '' }}
                                            @if ($product->hasVariants())
                                                · {{ $product->variants->count() }} {{ Str::plural('variant', $product->variants->count()) }}
                                            @endif
                                        </p>
                                    </div>
                                </div>
                            </td>
                            <td class="px-5 py-3 text-slate-600 dark:text-slate-300">
                                <p>{{ $product->category?->name ?? '—' }}</p>
                                <p class="text-xs text-slate-400">{{ $product->brand?->name ?? '' }}</p>
                            </td>
                            <td class="px-5 py-3">
                                <span class="{{ $product->type->badgeClass() }}">{{ $product->type->label() }}</span>
                            </td>
                            @if ($canSeeCost)
                                <td class="px-5 py-3 text-right tabular-nums text-slate-600 dark:text-slate-300">
                                    {{ number_format((float) $product->cost_price, 2) }}
                                </td>
                            @endif
                            <td class="px-5 py-3 text-right tabular-nums font-medium text-slate-900 dark:text-white">
                                @if ($product->hasVariants() && $range['min'] !== $range['max'])
                                    {{ number_format($range['min'], 2) }} – {{ number_format($range['max'], 2) }}
                                @else
                                    {{ number_format($range['min'], 2) }}
                                @endif
                            </td>
                            @if ($canSeeCost)
                                <td class="px-5 py-3 text-right tabular-nums">
                                    @php $margin = $product->marginPercent(); @endphp
                                    @if ($margin === null)
                                        <span class="text-slate-400">—</span>
                                    @else
                                        <span @class([
                                            'font-medium',
                                            'text-emerald-600 dark:text-emerald-400' => $margin >= 20,
                                            'text-amber-600 dark:text-amber-400' => $margin < 20 && $margin >= 0,
                                            'text-rose-600 dark:text-rose-400' => $margin < 0,
                                        ])>{{ number_format($margin, 1) }}%</span>
                                    @endif
                                </td>
                            @endif
                            <td class="px-5 py-3">
                                <span class="{{ $product->is_active ? 'badge-green' : 'badge-slate' }}">
                                    {{ $product->is_active ? 'Active' : 'Inactive' }}
                                </span>
                            </td>
                            <td class="px-5 py-3">
                                <div class="flex items-center justify-end gap-1">
                                    {{-- ⚠️ THE ONLY WAY IN for a product that has no stock yet.
                                         The Inventory list is built from `stocks` rows, and a
                                         product with no movement has none — so it never appears
                                         there, and every other link to this ledger comes FROM
                                         there. Without this, a new product's opening stock could
                                         only be entered by raising a purchase order, while the
                                         empty state cheerfully said stock appears once something
                                         is "adjusted". --}}
                                    @can(\App\Support\PermissionRegistry::INVENTORY_VIEW)
                                        @if ($product->track_inventory)
                                            <a href="{{ route('app.inventory.ledger', $product) }}" class="btn btn-ghost !px-2" title="Stock &amp; movements">
                                                <x-icon name="inventory" class="h-4 w-4" />
                                            </a>
                                        @endif
                                    @endcan

                                    @can(\App\Support\PermissionRegistry::PRODUCTS_UPDATE)
                                        <a href="{{ route('app.products.edit', $product) }}" class="btn btn-ghost !px-2" title="Edit">
                                            <x-icon name="pencil" class="h-4 w-4" />
                                        </a>
                                        <form method="POST" action="{{ route('app.products.toggle', $product) }}">
                                            @csrf
                                            <button type="submit" class="btn btn-ghost !px-2" title="{{ $product->is_active ? 'Deactivate' : 'Activate' }}">
                                                <x-icon name="{{ $product->is_active ? 'ban' : 'check-circle' }}" class="h-4 w-4" />
                                            </button>
                                        </form>
                                    @endcan
                                    @can(\App\Support\PermissionRegistry::PRODUCTS_DELETE)
                                        <form method="POST" action="{{ route('app.products.destroy', $product) }}"
                                              data-confirm="Delete this product? Anything with history is kept and archived instead.">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-ghost !px-2 text-rose-600 dark:text-rose-400" title="Delete">
                                                <x-icon name="trash" class="h-4 w-4" />
                                            </button>
                                        </form>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $columns }}" class="px-5 py-10 text-center text-slate-400">
                                @if (array_filter($filters))
                                    Nothing matches those filters.
                                @else
                                    No products yet — add your first one to get started.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($products->total() > min($pageSizes))
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 px-5 py-3 dark:border-slate-800">
                <div class="min-w-0 flex-1">{{ $products->links() }}</div>
                {{-- More per page = more ticked in one go. --}}
                <form method="GET" action="{{ route('app.products.index') }}" class="flex items-center gap-2 text-xs text-slate-500 dark:text-slate-400">
                    @foreach (array_filter($filters) as $key => $value)
                        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                    @endforeach
                    <label for="per_page">Per page</label>
                    <select id="per_page" name="per_page" class="input !w-auto !py-1" onchange="this.form.submit()">
                        @foreach ($pageSizes as $size)
                            <option value="{{ $size }}" @selected($perPage === $size)>{{ $size }}</option>
                        @endforeach
                    </select>
                    <noscript><button type="submit" class="btn btn-ghost">Show</button></noscript>
                </form>
            </div>
        @endif
    </div>

</x-layouts.app>

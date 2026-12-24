{{--
    Stock take (#30) — walk the shelves, type what is really there.

    Blank means "not counted" and is skipped; it is never read as zero. The
    "expected" figure travels with each line, so a sale made while somebody is
    counting is not mistaken for missing stock (see StockCountController).

    Works without JavaScript; Alpine only adds the live difference column.
--}}
<x-layouts.app title="Stock count">

    <x-flash />

    <form method="GET" class="card mb-5 grid grid-cols-1 gap-3 p-4 sm:grid-cols-4">
        <select name="branch" class="input text-sm" aria-label="Branch">
            @foreach ($branchOptions as $b)
                <option value="{{ $b->id }}" @selected($b->id === $branchId)>{{ $b->name }}</option>
            @endforeach
        </select>
        <select name="category" class="input text-sm" aria-label="Category">
            <option value="">All categories</option>
            @foreach ($categories as $c)
                <option value="{{ $c->id }}" @selected((string) $filters['category'] === (string) $c->id)>{{ $c->name }}</option>
            @endforeach
        </select>
        <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="Name, SKU or barcode" class="input text-sm" />
        <button type="submit" class="btn btn-secondary text-sm">Show</button>
    </form>

    <form method="POST" action="{{ route('app.inventory.count.store') }}" class="card overflow-hidden"
          data-confirm="Save this count?"
          data-confirm-body="Every difference is written to the stock ledger as a stock-take correction.">
        @csrf
        <input type="hidden" name="branch_id" value="{{ $branchId }}" />
        <input type="hidden" name="search" value="{{ $filters['search'] }}" />
        <input type="hidden" name="category" value="{{ $filters['category'] }}" />
        <input type="hidden" name="page" value="{{ $products->currentPage() }}" />

        <div class="border-b border-slate-100 px-5 py-4 dark:border-slate-800">
            <h2 class="text-base font-semibold text-slate-900 dark:text-white">Count what is on the shelf</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400">
                Type the number you actually count. Leave a line blank if you did not count it — blank is skipped, never
                treated as zero. Sales made while you count are not affected.
            </p>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500 dark:bg-slate-800/50 dark:text-slate-400">
                    <tr>
                        <th class="px-5 py-3 font-medium">Product</th>
                        <th class="px-5 py-3 text-right font-medium">System says</th>
                        <th class="px-5 py-3 font-medium">Counted</th>
                        <th class="px-5 py-3 text-right font-medium">Difference</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    @forelse ($rows as $i => $row)
                        <tr x-data="{ counted: @js((string) old("lines.$i.counted", '')), expected: @js((float) $row['expected']) }">
                            <td class="px-5 py-2.5">
                                <p class="font-medium text-slate-800 dark:text-slate-200">{{ $row['label'] }}</p>
                                @if ($row['sku'])
                                    <p class="text-xs text-slate-400">{{ $row['sku'] }}</p>
                                @endif
                                <input type="hidden" name="lines[{{ $i }}][product_id]" value="{{ $row['product_id'] }}" />
                                @if ($row['variant_id'])
                                    <input type="hidden" name="lines[{{ $i }}][variant_id]" value="{{ $row['variant_id'] }}" />
                                @endif
                                <input type="hidden" name="lines[{{ $i }}][expected]" value="{{ $row['expected'] }}" />
                            </td>
                            <td class="px-5 py-2.5 text-right tabular-nums text-slate-600 dark:text-slate-300">
                                {{ \App\Support\Format::quantity($row['expected']) }} {{ $row['unit'] }}
                            </td>
                            <td class="px-5 py-2.5">
                                <input type="number" step="any" min="0" inputmode="decimal"
                                       name="lines[{{ $i }}][counted]" x-model="counted"
                                       value="{{ old("lines.$i.counted") }}"
                                       class="input w-28 !py-1.5 text-sm" aria-label="Counted {{ $row['label'] }}" />
                            </td>
                            <td class="px-5 py-2.5 text-right tabular-nums">
                                <template x-if="counted !== ''">
                                    <span :class="Number(counted) - expected < 0 ? 'text-rose-600 dark:text-rose-400'
                                                 : (Number(counted) - expected > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-emerald-600 dark:text-emerald-400')"
                                          x-text="(() => { const d = Math.round((Number(counted) - expected) * 10000) / 10000;
                                                           return d === 0 ? 'matches' : (d > 0 ? '+' + d : d); })()"></span>
                                </template>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-5 py-10 text-center text-slate-400">
                                No stocked products match. Only products that track stock can be counted.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($rows !== [])
            <div class="flex flex-col gap-3 border-t border-slate-100 px-5 py-4 sm:flex-row sm:items-center dark:border-slate-800">
                <input type="text" name="notes" maxlength="500" value="{{ old('notes') }}"
                       placeholder="Notes — e.g. monthly count, shelf A" class="input flex-1 text-sm" />
                <button type="submit" class="btn btn-primary text-sm">Save count</button>
            </div>
        @endif

        @if ($products->hasPages())
            <div class="border-t border-slate-100 px-5 py-3 dark:border-slate-800">
                <p class="mb-2 text-xs text-slate-500 dark:text-slate-400">Save this page before moving to the next one.</p>
                {{ $products->links() }}
            </div>
        @endif
    </form>

</x-layouts.app>

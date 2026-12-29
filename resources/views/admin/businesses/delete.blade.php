<x-layouts.admin title="Delete business permanently">

    <x-flash />

    @php
        $label = [
            'sales' => 'Sales', 'sale_items' => 'Sale lines', 'products' => 'Products', 'customers' => 'Customers',
            'suppliers' => 'Suppliers', 'purchases' => 'Purchases', 'stock_movements' => 'Stock movements',
            'ledger_entries' => 'Account (udhaar) entries', 'expenses' => 'Expenses', 'users' => 'Staff logins',
            'branches' => 'Branches', 'audit_logs' => 'Activity log entries',
        ];
        $total = array_sum($counts);
    @endphp

    <div class="mx-auto max-w-3xl space-y-5">
        <div class="card border-rose-200 p-6 dark:border-rose-500/30">
            <div class="flex items-start gap-3">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-rose-100 text-rose-600 dark:bg-rose-500/15 dark:text-rose-400">
                    <x-icon name="trash" class="h-5 w-5" />
                </span>
                <div>
                    <h2 class="text-lg font-semibold text-slate-900 dark:text-white">Delete “{{ $business->name }}” permanently</h2>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                        Every sale, product, customer account, stock record, staff login and uploaded file of this shop is removed.
                        <span class="font-medium text-rose-600 dark:text-rose-400">This cannot be undone</span> from the app — only by restoring the backup taken below.
                    </p>
                </div>
            </div>

            <dl class="mt-5 grid grid-cols-2 gap-3 sm:grid-cols-3">
                @foreach ($label as $table => $name)
                    @if (($counts[$table] ?? 0) > 0)
                        <div class="rounded-lg bg-slate-50 px-3 py-2 dark:bg-slate-800/60">
                            <dt class="text-xs text-slate-500 dark:text-slate-400">{{ $name }}</dt>
                            <dd class="text-lg font-semibold tabular-nums text-slate-900 dark:text-white">{{ number_format($counts[$table]) }}</dd>
                        </div>
                    @endif
                @endforeach
            </dl>
            <p class="mt-2 text-xs text-slate-400">{{ number_format($total) }} rows in all, across {{ count(array_filter($counts)) }} tables.</p>
        </div>

        <div class="card p-6">
            <h3 class="font-semibold text-slate-900 dark:text-white">The last copy, taken first</h3>
            <ul class="mt-3 space-y-2 text-sm text-slate-600 dark:text-slate-300">
                <li class="flex gap-2">
                    <x-icon name="check" class="mt-0.5 h-4 w-4 shrink-0 text-emerald-600" />
                    <span>On this server: <code class="font-mono text-xs">{{ $localPath }}</code></span>
                </li>
                @if ($driveConnected)
                    <li class="flex gap-2">
                        <x-icon name="check" class="mt-0.5 h-4 w-4 shrink-0 text-emerald-600" />
                        <span>On Google Drive{{ $driveAccount ? ' ('.$driveAccount.')' : '' }} → <span class="font-medium">Deleted shops</span>. Kept forever — the 60-day clean-up never touches it.
                            If the upload fails, nothing is deleted.</span>
                    </li>
                @else
                    <li class="flex gap-2">
                        <x-icon name="alert" class="mt-0.5 h-4 w-4 shrink-0 text-amber-600" />
                        <span>Google Drive is not connected, so the only copy will be on this server.
                            <a href="{{ route('admin.backups.index') }}" class="font-medium text-brand-600 hover:underline dark:text-brand-400">Connect it first</a> if you want one off the machine.</span>
                    </li>
                @endif
            </ul>
        </div>

        <form method="POST" action="{{ route('admin.businesses.force-destroy', $business) }}" class="card p-6" autocomplete="off"
              data-confirm="Last chance: delete &quot;{{ $business->name }}&quot; and everything in it permanently?">
            @csrf
            @method('DELETE')

            <label for="confirm_name" class="block text-sm font-medium text-slate-700 dark:text-slate-300">
                Type the business name to confirm: <span class="select-all font-mono font-semibold text-slate-900 dark:text-white">{{ $business->name }}</span>
            </label>
            <input id="confirm_name" name="confirm_name" type="text" required class="input mt-2" autocomplete="off" spellcheck="false">
            @error('confirm_name') <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror

            <div class="mt-5 flex flex-wrap items-center justify-between gap-3">
                <a href="{{ route('admin.businesses.index', ['archived' => 1]) }}" class="btn btn-secondary">Cancel — keep it archived</a>
                <button type="submit" class="btn btn-danger"
                        onclick="if (this.form.checkValidity()) { this.innerText = 'Backing up, then deleting…'; }">
                    <x-icon name="trash" class="h-4 w-4" /> Back up and delete permanently
                </button>
            </div>
        </form>
    </div>

</x-layouts.admin>

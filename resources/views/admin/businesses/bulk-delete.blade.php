<x-layouts.admin title="Delete businesses permanently">

    <x-flash />

    <div class="mx-auto max-w-3xl space-y-5">
        <div class="card border-rose-200 p-6 dark:border-rose-500/30">
            <div class="flex items-start gap-3">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-rose-100 text-rose-600 dark:bg-rose-500/15 dark:text-rose-400">
                    <x-icon name="trash" class="h-5 w-5" />
                </span>
                <div>
                    <h2 class="text-lg font-semibold text-slate-900 dark:text-white">Delete {{ $shops->count() }} {{ Str::plural('business', $shops->count()) }} permanently</h2>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                        Every sale, product, customer account, stock record, staff login and uploaded file of these shops is removed.
                        <span class="font-medium text-rose-600 dark:text-rose-400">This cannot be undone</span> from the app — only by restoring the backup taken of each shop first.
                    </p>
                </div>
            </div>

            <ul class="mt-5 divide-y divide-slate-100 rounded-lg border border-slate-100 dark:divide-slate-800 dark:border-slate-800">
                @foreach ($shops as $shop)
                    <li class="flex items-center justify-between gap-3 px-4 py-2.5 text-sm">
                        <span class="font-medium text-slate-900 dark:text-white">{{ $shop['business']->name }}</span>
                        <span class="text-xs tabular-nums text-slate-500 dark:text-slate-400">{{ number_format($shop['rows']) }} rows</span>
                    </li>
                @endforeach
            </ul>
            <p class="mt-2 text-xs text-slate-400">{{ number_format($shops->sum('rows')) }} rows in all.</p>
        </div>

        <div class="card p-6">
            <h3 class="font-semibold text-slate-900 dark:text-white">The last copy of each shop, taken first</h3>
            <ul class="mt-3 space-y-2 text-sm text-slate-600 dark:text-slate-300">
                <li class="flex gap-2">
                    <x-icon name="check" class="mt-0.5 h-4 w-4 shrink-0 text-emerald-600" />
                    <span>On this server: <code class="font-mono text-xs">{{ $localPath }}</code></span>
                </li>
                @if ($driveConnected)
                    <li class="flex gap-2">
                        <x-icon name="check" class="mt-0.5 h-4 w-4 shrink-0 text-emerald-600" />
                        <span>On Google Drive{{ $driveAccount ? ' ('.$driveAccount.')' : '' }} → <span class="font-medium">Deleted shops</span>.
                            A shop whose copy does not upload is not deleted; the others carry on.</span>
                    </li>
                @else
                    <li class="flex gap-2">
                        <x-icon name="alert" class="mt-0.5 h-4 w-4 shrink-0 text-amber-600" />
                        <span>Google Drive is not connected, so the only copies will be on this server.
                            <a href="{{ route('admin.backups.index') }}" class="font-medium text-brand-600 hover:underline dark:text-brand-400">Connect it first</a> if you want them off the machine.</span>
                    </li>
                @endif
            </ul>
        </div>

        <form method="POST" action="{{ route('admin.businesses.bulk.destroy') }}" class="card p-6" autocomplete="off"
              data-confirm="Last chance: delete these {{ $shops->count() }} shops and everything in them permanently?">
            @csrf
            @method('DELETE')
            @foreach ($shops as $shop)
                <input type="hidden" name="ids[]" value="{{ $shop['business']->id }}">
            @endforeach

            <label for="confirm_phrase" class="block text-sm font-medium text-slate-700 dark:text-slate-300">
                Type <span class="select-all font-mono font-semibold text-slate-900 dark:text-white">{{ $phrase }}</span> to confirm
            </label>
            <input id="confirm_phrase" name="confirm_phrase" type="text" required class="input mt-2" autocomplete="off" spellcheck="false">
            @error('confirm_phrase') <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror

            <div class="mt-5 flex flex-wrap items-center justify-between gap-3">
                <a href="{{ route('admin.businesses.index', ['archived' => 1]) }}" class="btn btn-secondary">Cancel — keep them archived</a>
                <button type="submit" class="btn btn-danger"
                        onclick="if (this.form.checkValidity()) { this.innerText = 'Backing up, then deleting…'; }">
                    <x-icon name="trash" class="h-4 w-4" /> Back up and delete permanently
                </button>
            </div>
        </form>
    </div>

</x-layouts.admin>

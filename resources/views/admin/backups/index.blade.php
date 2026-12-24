<x-layouts.admin title="Backups">

    <x-flash />

    @php
        $local = fn ($at) => $at?->copy()->setTimezone($tz)->format('d M Y, h:i A');
        $size = function (int $bytes): string {
            $units = ['B', 'KB', 'MB', 'GB'];
            $i = 0;
            $n = (float) $bytes;
            while ($n >= 1024 && $i < count($units) - 1) { $n /= 1024; $i++; }
            return round($n, $i === 0 ? 0 : 1).' '.$units[$i];
        };
    @endphp

    @unless ($cronAlive)
        <div class="mb-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300">
            <p class="font-semibold">The server's cron is not running, so nothing happens by itself at night.</p>
            <p class="mt-1">
                "Backup now" below still works. For the nightly copy, add this cron job on the server (aaPanel → Cron → Shell script, every minute):
            </p>
            <code class="mt-2 block overflow-x-auto rounded bg-white/70 px-3 py-2 font-mono text-xs dark:bg-slate-900/60">su -s /bin/sh {{ $webUser }} -c 'cd {{ base_path() }} &amp;&amp; {{ $php }} artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1'</code>
            <p class="mt-2 text-xs">Run as <span class="font-mono">{{ $webUser }}</span>, the user the site runs as — aaPanel's cron runs as root, and root-owned log files stop the site writing its own.</p>
        </div>
    @endunless

    <div class="grid grid-cols-1 gap-5 xl:grid-cols-3">

        {{-- ───────────────────────────── Google Drive ───────────────────────────── --}}
        <div class="space-y-5">
            <div class="card p-5">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h3 class="font-semibold text-slate-900 dark:text-white">Google Drive</h3>
                        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                            A copy off this server. A backup on the same machine survives a mistake — not a dead disk or a hacked server.
                        </p>
                    </div>
                    @if ($connected)
                        <span class="badge-green shrink-0">Connected</span>
                    @else
                        <span class="badge-slate shrink-0">Not connected</span>
                    @endif
                </div>

                @if ($connected)
                    <dl class="mt-4 space-y-2 text-sm">
                        <div class="flex justify-between gap-3"><dt class="text-slate-500">Account</dt><dd class="font-medium text-slate-900 dark:text-white">{{ $account ?: '—' }}</dd></div>
                        <div class="flex justify-between gap-3"><dt class="text-slate-500">Folder</dt><dd class="text-right font-medium text-slate-900 dark:text-white">{{ $folder }}</dd></div>
                        <div class="flex justify-between gap-3"><dt class="text-slate-500">Kept for</dt><dd class="font-medium text-slate-900 dark:text-white">{{ $retention }} days</dd></div>
                    </dl>

                    <form method="POST" action="{{ route('admin.backups.run') }}" class="mt-5">
                        @csrf
                        <button type="submit" class="btn btn-primary w-full justify-center"
                                onclick="this.disabled = true; this.form.submit(); this.innerText = 'Sending… this can take a few minutes';">
                            <x-icon name="cloud-upload" class="h-4 w-4" /> Backup now
                        </button>
                    </form>

                    <form method="POST" action="{{ route('admin.backups.google.disconnect') }}" class="mt-3"
                          data-confirm="Disconnect Google Drive? Nightly copies stop. Backups already on Drive stay there.">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-secondary w-full justify-center">Disconnect</button>
                    </form>
                @elseif ($hasCredentials)
                    <form method="POST" action="{{ route('admin.backups.google.connect') }}" class="mt-5">
                        @csrf
                        <button type="submit" class="btn btn-primary w-full justify-center">
                            <x-icon name="cloud-upload" class="h-4 w-4" /> Connect Google Drive
                        </button>
                    </form>
                    <p class="mt-2 text-xs text-slate-400">Google asks which account to use. This app can only see the files it puts there itself.</p>
                @endif
            </div>

            {{-- ── step 1: the Google client ── --}}
            <div class="card p-5">
                <h3 class="font-semibold text-slate-900 dark:text-white">Google client</h3>

                <details class="mt-2 text-sm text-slate-600 dark:text-slate-300" @unless ($hasCredentials) open @endunless>
                    <summary class="cursor-pointer font-medium text-brand-600 dark:text-brand-400">How to get these (one time, ~5 minutes)</summary>
                    <ol class="mt-3 list-decimal space-y-2 pl-5">
                        <li>Open <span class="font-medium">console.cloud.google.com</span> and make a project (any name).</li>
                        <li><span class="font-medium">APIs &amp; Services → Library</span> → search "Google Drive API" → <span class="font-medium">Enable</span>.</li>
                        <li><span class="font-medium">OAuth consent screen</span>: type External, fill the app name and your email.
                            Then set <span class="font-medium">Publishing status → In production</span>.
                            <span class="block text-xs text-amber-700 dark:text-amber-400">Left on "Testing", Google cuts the connection after 7 days. This app asks only for its own files, so no Google review is needed.</span></li>
                        <li><span class="font-medium">Credentials → Create credentials → OAuth client ID</span> → type "Web application".</li>
                        <li>Under <span class="font-medium">Authorised redirect URIs</span> add exactly:
                            <code class="mt-1 block break-all rounded bg-slate-100 px-2 py-1 font-mono text-xs dark:bg-slate-800">{{ $redirectUri }}</code></li>
                        <li>Copy the Client ID and Client secret into the boxes below.</li>
                    </ol>
                </details>

                <form method="POST" action="{{ route('admin.backups.credentials') }}" class="mt-4 space-y-3" autocomplete="off">
                    @csrf
                    <div>
                        <label for="client_id" class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-300">Client ID</label>
                        <input id="client_id" name="client_id" type="text" required maxlength="255" class="input font-mono text-xs"
                               value="{{ old('client_id', $clientId) }}" placeholder="1234-abcd.apps.googleusercontent.com" />
                        @error('client_id') <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="client_secret" class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-300">Client secret</label>
                        <input id="client_secret" name="client_secret" type="password" maxlength="255" class="input font-mono text-xs"
                               autocomplete="new-password"
                               placeholder="{{ $hasCredentials ? 'Saved — leave empty to keep it' : 'GOCSPX-…' }}" />
                        @error('client_secret') <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
                        <p class="mt-1 text-xs text-slate-400">Stored encrypted. It is never shown again, here or anywhere.</p>
                    </div>
                    <button type="submit" class="btn btn-secondary">Save</button>
                </form>
            </div>
        </div>

        {{-- ───────────────────────────── history ───────────────────────────── --}}
        <div class="space-y-5 xl:col-span-2">
            <div class="card p-5">
                <h3 class="font-semibold text-slate-900 dark:text-white">How it is laid out on Drive</h3>
                <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                    Every night after the server backup at 01:00 UTC ({{ now()->setTime(1, 0)->setTimezone($tz)->format('h:i A') }} Pakistan time), and whenever you press "Backup now".
                </p>
                <pre class="mt-3 overflow-x-auto rounded-lg bg-slate-50 p-3 font-mono text-xs leading-relaxed text-slate-700 dark:bg-slate-900 dark:text-slate-300">{{ $folder }}/
├── Whole system/2026-12/pos-backup-2026-12-24-010000.zip   ← every shop together
└── Shops/
    ├── Ali Traders (#7)/2026-12/ali-traders_2026-12-24_06-00.zip
    └── Bilal Store (#9)/2026-12/bilal-store_2026-12-24_06-00.zip</pre>
                <p class="mt-3 text-xs text-slate-400">
                    A shop's file holds its data (shop.sql), its pictures and receipts, and a manifest. It restores that one shop without rewinding the others.
                    Copies older than {{ $retention }} days are removed — only files this app uploaded.
                </p>
            </div>

            <div class="card overflow-hidden">
                <div class="border-b border-slate-100 px-5 py-4 dark:border-slate-800">
                    <h3 class="font-semibold text-slate-900 dark:text-white">What reached Google Drive</h3>
                </div>

                @if ($runs->isEmpty())
                    <p class="px-5 py-10 text-center text-sm text-slate-400">Nothing has been sent yet.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500 dark:bg-slate-800/50 dark:text-slate-400">
                                <tr>
                                    <th class="px-5 py-3 font-medium">When ({{ $tz === 'Asia/Karachi' ? 'Pakistan' : $tz }})</th>
                                    <th class="px-5 py-3 font-medium">Result</th>
                                    <th class="px-5 py-3 font-medium">Shops</th>
                                    <th class="px-5 py-3 font-medium">Whole system</th>
                                    <th class="px-5 py-3 text-right font-medium">Size</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                @foreach ($runs as $run)
                                    <tr class="align-top">
                                        <td class="px-5 py-3 whitespace-nowrap">
                                            <span class="text-slate-900 dark:text-white">{{ $local($run->started_at) }}</span>
                                            <span class="block text-xs text-slate-400">
                                                {{ $run->trigger === 'manual' ? 'Backup now'.($run->admin ? ' · '.$run->admin->name : '') : 'Nightly' }}
                                            </span>
                                        </td>
                                        <td class="px-5 py-3">
                                            <span class="{{ $run->badgeClass() }}">{{ $run->label() }}</span>
                                            @if ($run->failures)
                                                <ul class="mt-2 space-y-1 text-xs text-rose-600 dark:text-rose-400">
                                                    @foreach ($run->failures as $failure)
                                                        <li><span class="font-medium">{{ $failure['what'] }}:</span> {{ $failure['why'] }}</li>
                                                    @endforeach
                                                </ul>
                                            @endif
                                        </td>
                                        <td class="px-5 py-3 whitespace-nowrap text-slate-700 dark:text-slate-300">{{ $run->shops_uploaded }} / {{ $run->shops_total }}</td>
                                        <td class="px-5 py-3 text-slate-700 dark:text-slate-300">
                                            @if ($run->full_file)
                                                <x-icon name="check" class="inline h-4 w-4 text-emerald-600" />
                                            @else
                                                <span class="text-slate-400">—</span>
                                            @endif
                                        </td>
                                        <td class="px-5 py-3 text-right whitespace-nowrap text-slate-700 dark:text-slate-300">{{ $size((int) $run->bytes_uploaded) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="px-5 py-3">{{ $runs->links() }}</div>
                @endif
            </div>
        </div>
    </div>

</x-layouts.admin>

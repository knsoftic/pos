{{--
    Till history (#139).

    Every counted drawer, newest first. The over/short is said once, in red,
    at the moment of closing — this is where it is still there next week.

    Times go through Format::, never ->format(): the columns are stored in
    UTC and a till closed at 11 at night in Karachi must not show up on the
    wrong day here.
--}}
<x-layouts.app title="Till history">

    <x-flash />

    <div class="card overflow-hidden">
        <div class="flex items-center justify-between gap-3 border-b border-slate-100 px-5 py-4 dark:border-slate-800">
            <div>
                <h2 class="text-base font-semibold text-slate-900 dark:text-white">Till history</h2>
                <p class="text-xs text-slate-500 dark:text-slate-400">
                    What each drawer should have held, what was counted, and the difference — stamped when it was closed.
                </p>
            </div>
            <a href="{{ route('app.pos.index') }}" class="btn btn-secondary whitespace-nowrap text-sm">Back to POS</a>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500 dark:bg-slate-800/50 dark:text-slate-400">
                    <tr>
                        <th class="px-5 py-3 font-medium">Opened</th>
                        <th class="px-5 py-3 font-medium">By</th>
                        <th class="px-5 py-3 text-right font-medium">Float</th>
                        <th class="px-5 py-3 text-right font-medium">Cash sales</th>
                        <th class="px-5 py-3 text-right font-medium">In / out</th>
                        <th class="px-5 py-3 text-right font-medium">Expected</th>
                        <th class="px-5 py-3 text-right font-medium">Counted</th>
                        <th class="px-5 py-3 text-right font-medium">Difference</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    @forelse ($sessions as $s)
                        <tr>
                            <td class="px-5 py-3">
                                <p class="font-medium text-slate-800 dark:text-slate-200">{{ \App\Support\Format::dateTime($s->opened_at) }}</p>
                                <p class="text-xs text-slate-400">
                                    @if ($s->isOpen())
                                        Still open
                                    @else
                                        Closed {{ \App\Support\Format::time($s->closed_at) }}
                                    @endif
                                    · {{ $s->branch?->name }}@if ($s->counter) · {{ $s->counter->name }}@endif
                                </p>
                            </td>
                            <td class="px-5 py-3 text-slate-600 dark:text-slate-300">{{ $s->user?->name ?? '—' }}</td>
                            <td class="px-5 py-3 text-right tabular-nums">{{ money($s->opening_float) }}</td>
                            <td class="px-5 py-3 text-right tabular-nums">
                                {{ money($s->cash_sales) }}
                                @if ((float) $s->cash_refunds > 0)
                                    <span class="block text-xs text-rose-500">−{{ money($s->cash_refunds) }} refunds</span>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-right tabular-nums text-xs">
                                <span class="block text-emerald-600 dark:text-emerald-400">+{{ money($s->cash_in) }}</span>
                                <span class="block text-rose-600 dark:text-rose-400">−{{ money($s->cash_out) }}</span>
                            </td>
                            <td class="px-5 py-3 text-right tabular-nums font-medium">{{ money($s->expectedCash()) }}</td>
                            <td class="px-5 py-3 text-right tabular-nums">{{ $s->counted_cash === null ? '—' : money($s->counted_cash) }}</td>
                            <td class="px-5 py-3 text-right">
                                <span class="{{ $s->differenceBadgeClass() }}">{{ $s->differenceLabel() }}</span>
                                @if ($s->closing_notes)
                                    <p class="mt-1 text-xs text-slate-400">{{ $s->closing_notes }}</p>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-5 py-10 text-center text-slate-400">
                                No till has been opened yet. Open one from the POS screen with the cash you start the day with.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($sessions->hasPages())
            <div class="border-t border-slate-100 px-5 py-3 dark:border-slate-800">{{ $sessions->links() }}</div>
        @endif
    </div>

</x-layouts.app>

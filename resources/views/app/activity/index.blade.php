{{--
    Activity log (#61, #177) — who did what, and when.

    Read-only. Every time goes through Format:: so it shows in the shop's own
    clock; the rows are stored in UTC.

    "Before → after" is shown for edits, because "Ali changed the price of
    Cola" is only half an answer — the owner's next question is always "from
    what to what?".
--}}
@php
    use App\Services\AuditService;
    use App\Support\Format;
    use Illuminate\Support\Str;

    $who = function ($log) use ($names) {
        return match ($log->actor_type) {
            AuditService::ACTOR_USER => $names[$log->actor_id] ?? 'Former staff member',
            AuditService::ACTOR_ADMIN => config('brand.name', 'Platform').' support',
            default => 'System',
        };
    };

    /*
     | ⚠️ The log must not become a side door: somebody allowed to read the
     | trail but not to see cost prices sees that a cost changed — not to
     | what. Same rule as the product screen itself.
     */
    $costHidden = ! auth()->user()->can(\App\Support\PermissionRegistry::PRODUCTS_VIEW_COST);
    $costFields = ['cost_price', 'cost', 'unit_cost', 'average_cost'];

    $show = function ($value): string {
        if ($value === null || $value === '') {
            return '—';
        }
        if (is_string($value) && is_numeric($value) && str_contains($value, '.')) {
            return number_format((float) $value, 2);
        }
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        if (is_array($value)) {
            return Str::limit(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 80);
        }

        return Str::limit((string) $value, 80);
    };
@endphp

<x-layouts.app title="Activity log">

    <x-flash />

    {{-- Filters --}}
    <form method="GET" class="card mb-5 grid grid-cols-1 gap-3 p-4 sm:grid-cols-2 lg:grid-cols-6">
        <select name="user" class="input text-sm lg:col-span-1">
            <option value="">Everyone</option>
            @foreach ($people as $p)
                <option value="{{ $p->id }}" @selected((string) $filters['user'] === (string) $p->id)>
                    {{ $p->name }}{{ $p->deleted_at ? ' (left)' : '' }}
                </option>
            @endforeach
        </select>

        <select name="area" class="input text-sm lg:col-span-1">
            <option value="">Everything</option>
            @foreach ($areas as $value => $label)
                <option value="{{ $value }}" @selected($filters['area'] === $value)>{{ $label }}</option>
            @endforeach
        </select>

        <input type="date" name="from" value="{{ $filters['from'] }}" class="input text-sm" aria-label="From" />
        <input type="date" name="to" value="{{ $filters['to'] }}" class="input text-sm" aria-label="To" />

        <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="Search — e.g. an invoice number"
               class="input text-sm" />

        <div class="flex gap-2">
            <button type="submit" class="btn btn-primary flex-1 text-sm">Filter</button>
            @if (array_filter($filters))
                <a href="{{ route('app.activity.index') }}" class="btn btn-secondary text-sm">Clear</a>
            @endif
        </div>
    </form>

    <div class="card overflow-hidden">
        <div class="border-b border-slate-100 px-5 py-4 dark:border-slate-800">
            <h2 class="text-base font-semibold text-slate-900 dark:text-white">Who did what, and when</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400">
                Every login, sale, void, refund, price change and till count — written as it happened, and never edited.
            </p>
        </div>

        <ul class="divide-y divide-slate-100 dark:divide-slate-800">
            @forelse ($logs as $log)
                @php
                    $props = is_array($log->properties) ? $log->properties : [];
                    $isChange = isset($props['before'], $props['after']) && is_array($props['before']) && is_array($props['after']);
                    $changed = $isChange
                        ? collect($props['after'])->filter(fn ($v, $k) => ($props['before'][$k] ?? null) != $v)
                        : collect();
                    $extra = $isChange ? collect() : collect($props)
                        ->reject(fn ($v) => is_array($v) && count($v) > 6)
                        ->reject(fn ($v, $k) => $costHidden && in_array($k, $costFields, true));
                @endphp
                <li class="flex gap-4 px-5 py-3 text-sm">
                    <div class="w-32 shrink-0 text-xs text-slate-500 dark:text-slate-400">
                        <p class="font-medium text-slate-700 dark:text-slate-300">{{ Format::date($log->created_at) }}</p>
                        <p class="tabular-nums">{{ Format::time($log->created_at) }}</p>
                    </div>

                    <div class="min-w-0 flex-1">
                        <p class="text-slate-800 dark:text-slate-200">
                            <span class="font-semibold">{{ $who($log) }}</span>
                            <span class="text-slate-400">·</span>
                            {{ $log->description ?: Str::headline(str_replace('.', ' ', $log->event)) }}
                        </p>

                        @if ($changed->isNotEmpty())
                            <ul class="mt-1 space-y-0.5 text-xs text-slate-500 dark:text-slate-400">
                                @foreach ($changed as $field => $after)
                                    <li>
                                        {{ Str::headline($field) }}:
                                        @if ($costHidden && in_array($field, $costFields, true))
                                            <span class="italic">changed</span>
                                        @else
                                            <span class="line-through decoration-rose-400">{{ $show($props['before'][$field] ?? null) }}</span>
                                            →
                                            <span class="font-medium text-slate-700 dark:text-slate-200">{{ $show($after) }}</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @elseif ($extra->isNotEmpty() || $log->ip_address)
                            <details class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                <summary class="cursor-pointer hover:text-slate-700 dark:hover:text-slate-200">Details</summary>
                                <dl class="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5">
                                    @foreach ($extra as $key => $value)
                                        <dt>{{ Str::headline((string) $key) }}</dt>
                                        <dd class="break-all text-slate-700 dark:text-slate-300">{{ $show($value) }}</dd>
                                    @endforeach
                                    @if ($log->ip_address)
                                        <dt>From</dt>
                                        <dd class="text-slate-700 dark:text-slate-300">{{ $log->ip_address }}</dd>
                                    @endif
                                </dl>
                            </details>
                        @endif
                    </div>

                    <span class="badge-slate h-fit shrink-0 text-xs">{{ Str::headline(Str::before($log->event, '.')) }}</span>
                </li>
            @empty
                <li class="px-5 py-10 text-center text-slate-400">
                    @if (array_filter($filters))
                        Nothing matches those filters.
                    @else
                        Nothing recorded yet. Sales, logins and changes will appear here as they happen.
                    @endif
                </li>
            @endforelse
        </ul>

        @if ($logs->hasPages())
            <div class="border-t border-slate-100 px-5 py-3 dark:border-slate-800">{{ $logs->links() }}</div>
        @endif
    </div>

</x-layouts.app>

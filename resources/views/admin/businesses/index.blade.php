<x-layouts.admin title="Businesses">

    <x-flash />

    {{-- ---------------------------------------------------------- stat cards --}}
    <div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
        @foreach ([
            ['label' => 'Total tenants', 'value' => $stats['total'], 'icon' => 'building', 'tone' => 'text-brand-600 dark:text-brand-400'],
            ['label' => 'Active', 'value' => $stats['active'], 'icon' => 'check-circle', 'tone' => 'text-emerald-600 dark:text-emerald-400'],
            ['label' => 'Suspended', 'value' => $stats['suspended'], 'icon' => 'ban', 'tone' => 'text-amber-600 dark:text-amber-400'],
            ['label' => 'On trial', 'value' => $stats['trialing'], 'icon' => 'zap', 'tone' => 'text-slate-600 dark:text-slate-300'],
        ] as $card)
            <div class="card p-4">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs uppercase tracking-wide text-slate-400">{{ $card['label'] }}</p>
                    <x-icon :name="$card['icon']" class="h-4 w-4 {{ $card['tone'] }}" />
                </div>
                <p class="mt-1 text-2xl font-bold tabular-nums text-slate-900 dark:text-white">{{ number_format($card['value']) }}</p>
            </div>
        @endforeach
    </div>

    {{-- -------------------------------------------------------- live / archived --}}
    <div class="mb-4 flex flex-wrap items-center gap-2">
        <a href="{{ route('admin.businesses.index') }}"
           @class(['btn', 'btn-primary' => ! $filters['archived'], 'btn-secondary' => $filters['archived']])>
            <x-icon name="building" class="h-4 w-4" /> Businesses
        </a>
        <a href="{{ route('admin.businesses.index', ['archived' => 1]) }}"
           @class(['btn', 'btn-primary' => $filters['archived'], 'btn-secondary' => ! $filters['archived']])>
            <x-icon name="archive" class="h-4 w-4" /> Archived ({{ number_format($stats['archived']) }})
        </a>
    </div>

    @if ($filters['archived'])
        <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300">
            Archived shops are locked: their people cannot sign in. <span class="font-medium">Restore</span> brings one back exactly as it was.
            <span class="font-medium">Delete permanently</span> takes a backup first, then removes every row and file — that cannot be undone.
        </div>
    @endif

    {{-- ------------------------------------------------------------- filters --}}
    <form method="GET" action="{{ route('admin.businesses.index') }}" class="card mb-4 p-4">
        @if ($filters['archived'])
            <input type="hidden" name="archived" value="1">
        @endif
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <div class="lg:col-span-2">
                <label class="label" for="search">Search</label>
                <input id="search" name="search" type="search" value="{{ $filters['search'] }}"
                       class="input" placeholder="Name, slug, email or phone">
            </div>

            <div>
                <label class="label" for="status">Account status</label>
                <select id="status" name="status" class="input">
                    <option value="">Any</option>
                    @foreach ($statuses as $value => $label)
                        <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="label" for="plan">Plan</label>
                <select id="plan" name="plan" class="input">
                    <option value="">Any</option>
                    @foreach ($plans as $plan)
                        <option value="{{ $plan->slug }}" @selected($filters['plan'] === $plan->slug)>{{ $plan->name }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="label" for="subscription">Subscription</label>
                <select id="subscription" name="subscription" class="input">
                    <option value="">Any</option>
                    @foreach (\App\Enums\SubscriptionStatus::options() as $value => $label)
                        <option value="{{ $value }}" @selected($filters['subscription'] === $value)>{{ $label }}</option>
                    @endforeach
                    <option value="none" @selected($filters['subscription'] === 'none')>No subscription</option>
                </select>
            </div>
        </div>

        <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
            {{-- Honest about the one filter that cannot be done in SQL. --}}
            <p class="text-xs text-slate-400">
                @if ($filters['subscription'] !== '')
                    Subscription state is derived from dates, so that filter narrows the current page only.
                @endif
            </p>
            <div class="flex items-center gap-2">
                @if (array_filter($filters))
                    <a href="{{ route('admin.businesses.index') }}" class="btn btn-ghost">Clear</a>
                @endif
                <button type="submit" class="btn btn-secondary">
                    <x-icon name="filter" class="h-4 w-4" /> Apply
                </button>
                <a href="{{ route('admin.businesses.create') }}" class="btn btn-primary">
                    <x-icon name="plus" class="h-4 w-4" /> New business
                </a>
            </div>
        </div>
    </form>

    {{-- ------------------------------------------------------- bulk actions --}}
    @if ($businesses->count() > 0)
        <x-bulk-select />

        <div data-bulk-bar class="hidden card mb-4 border-brand-200 p-4 dark:border-brand-500/30">
            <div class="flex flex-wrap items-center gap-2">
                <p class="mr-auto text-sm text-slate-700 dark:text-slate-200">
                    <span class="font-semibold" data-bulk-count>0</span> selected
                    <button type="button" data-bulk-clear class="ml-2 text-slate-500 hover:underline dark:text-slate-400">Clear</button>
                </p>

                @if ($filters['archived'])
                    <form method="POST" action="{{ route('admin.businesses.bulk.restore') }}" data-bulk-form
                          data-bulk-confirm="Restore :count business(es)?" data-confirm-danger="0"
                          data-confirm-body="Their people can sign in again, with everything as it was.">
                        @csrf
                        <button type="submit" class="btn btn-secondary">
                            <x-icon name="refresh" class="h-4 w-4" /> Restore
                        </button>
                    </form>
                    {{-- GET: the next page shows what goes and asks for the typed phrase. --}}
                    <form method="GET" action="{{ route('admin.businesses.bulk.delete') }}" data-bulk-form>
                        <button type="submit" class="btn btn-danger">
                            <x-icon name="trash" class="h-4 w-4" /> Delete permanently
                        </button>
                    </form>
                @else
                    <button type="button" class="btn btn-secondary" data-bulk-toggle="#bulk-edit">
                        <x-icon name="pencil" class="h-4 w-4" /> Bulk edit
                    </button>
                    <form method="POST" action="{{ route('admin.businesses.bulk.status') }}" data-bulk-form
                          data-bulk-confirm="Activate :count business(es)?" data-confirm-danger="0">
                        @csrf
                        <input type="hidden" name="status" value="{{ \App\Models\Business::STATUS_ACTIVE }}">
                        <button type="submit" class="btn btn-secondary">
                            <x-icon name="check-circle" class="h-4 w-4" /> Activate
                        </button>
                    </form>
                    <form method="POST" action="{{ route('admin.businesses.bulk.status') }}" data-bulk-form
                          data-bulk-confirm="Suspend :count business(es)?"
                          data-confirm-body="Their people are signed out on their next request and cannot sign in until you activate them.">
                        @csrf
                        <input type="hidden" name="status" value="{{ \App\Models\Business::STATUS_SUSPENDED }}">
                        <button type="submit" class="btn btn-secondary">
                            <x-icon name="ban" class="h-4 w-4" /> Suspend
                        </button>
                    </form>
                    <form method="POST" action="{{ route('admin.businesses.bulk.archive') }}" data-bulk-form
                          data-bulk-confirm="Archive :count business(es)?"
                          data-confirm-body="Step 1 of deleting. Their people are signed out and cannot sign in until you restore them. Nothing is deleted.">
                        @csrf
                        <button type="submit" class="btn btn-danger">
                            <x-icon name="archive" class="h-4 w-4" /> Archive
                        </button>
                    </form>
                @endif
            </div>

            @unless ($filters['archived'])
                <form id="bulk-edit" method="POST" action="{{ route('admin.businesses.bulk.update') }}" data-bulk-form
                      data-bulk-confirm="Change :count business(es)?" data-confirm-danger="0"
                      data-confirm-body="Only the fields you filled in change. A plan change carries over the days already paid for."
                      data-confirm-label="Yes, apply"
                      class="hidden mt-4 border-t border-slate-100 pt-4 dark:border-slate-800">
                    @csrf
                    <p class="mb-3 text-sm text-slate-500 dark:text-slate-400">
                        Fill in only what should change for the <span class="font-semibold" data-bulk-count>0</span> selected. Empty means "keep as is".
                    </p>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <label class="label" for="bulk-status">Account status</label>
                            <select id="bulk-status" name="status" class="input">
                                <option value="">Keep as is</option>
                                <option value="{{ \App\Models\Business::STATUS_ACTIVE }}">Active</option>
                                <option value="{{ \App\Models\Business::STATUS_SUSPENDED }}">Suspended</option>
                            </select>
                        </div>
                        <div>
                            <label class="label" for="bulk-plan">Move to plan</label>
                            <select id="bulk-plan" name="plan_id" class="input">
                                <option value="">Keep as is</option>
                                @foreach ($plans as $plan)
                                    <option value="{{ $plan->id }}">{{ $plan->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="label" for="bulk-cycle">Billing cycle (with a plan)</label>
                            <select id="bulk-cycle" name="billing_cycle" class="input">
                                <option value="">—</option>
                                @foreach (\App\Enums\BillingCycle::options() as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="label" for="bulk-extend">Extend subscription by (days)</label>
                            <input id="bulk-extend" name="extend_days" type="number" min="1" max="3650" class="input" placeholder="Keep as is">
                        </div>
                    </div>
                    <div class="mt-4 flex items-center justify-end gap-2">
                        <button type="button" class="btn btn-ghost" data-bulk-toggle="#bulk-edit">Cancel</button>
                        <button type="submit" class="btn btn-primary">
                            <x-icon name="check" class="h-4 w-4" /> Apply to <span data-bulk-count>0</span>
                        </button>
                    </div>
                </form>
            @endunless
        </div>
    @endif

    {{-- ---------------------------------------------------------------- list --}}
    <div class="table-wrap">
        <table class="w-full min-w-[860px] text-sm">
            <thead>
                <tr>
                    <th class="th w-10">
                        <input type="checkbox" data-bulk-page aria-label="Select every business on this page"
                               class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500 dark:border-slate-600">
                    </th>
                    <th class="th text-left">Business</th>
                    <th class="th text-left">Plan</th>
                    <th class="th text-left">Subscription</th>
                    <th class="th text-left">Renews / expires</th>
                    <th class="th text-right">Users</th>
                    <th class="th text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($businesses as $business)
                    @php
                        $subscription = $business->currentSubscription;
                        $status = $subscription?->effectiveStatus();
                    @endphp
                    <tr>
                        <td class="td w-10">
                            <input type="checkbox" data-bulk-item value="{{ $business->id }}" aria-label="Select {{ $business->name }}"
                                   class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500 dark:border-slate-600">
                        </td>
                        <td class="td">
                            @if ($business->trashed())
                                <span class="font-medium text-slate-900 dark:text-white">{{ $business->name }}</span>
                                <span class="block text-xs text-rose-600 dark:text-rose-400">Archived {{ $business->deleted_at?->format('d M Y') }}</span>
                            @else
                                <a href="{{ route('admin.businesses.show', $business) }}" class="font-medium text-slate-900 hover:underline dark:text-white">
                                    {{ $business->name }}
                                </a>
                            @endif
                            <div class="mt-0.5 flex flex-wrap items-center gap-2">
                                <span class="text-xs text-slate-400">{{ $business->slug }}</span>
                                <span class="{{ $business->statusBadgeClass() }}">{{ $statuses[$business->status] ?? $business->status }}</span>
                            </div>
                        </td>

                        <td class="td">
                            @if ($subscription?->plan)
                                <span class="text-slate-700 dark:text-slate-300">{{ $subscription->plan->name }}</span>
                                <span class="block text-xs text-slate-400">{{ $subscription->billing_cycle->label() }}</span>
                            @else
                                <span class="text-xs text-slate-400">—</span>
                            @endif
                        </td>

                        <td class="td">
                            @if ($status)
                                <span class="{{ $status->badgeClass() }}">{{ $status->label() }}</span>
                                @if ($subscription->isInGrace())
                                    <span class="badge-amber ml-1">Grace</span>
                                @endif
                            @else
                                <span class="badge-slate">None</span>
                            @endif
                        </td>

                        <td class="td whitespace-nowrap">
                            @if ($subscription === null)
                                <span class="text-xs text-slate-400">—</span>
                            @elseif ($subscription->neverExpires())
                                <span class="text-xs text-slate-500 dark:text-slate-400">Never expires</span>
                            @else
                                @php $days = $subscription->daysRemaining(); @endphp
                                <span class="text-slate-700 dark:text-slate-300">{{ $subscription->ends_at?->format('d M Y') ?? '—' }}</span>
                                @if ($days !== null)
                                    <span @class([
                                        'block text-xs',
                                        'text-rose-600 dark:text-rose-400' => $days <= 0,
                                        'text-amber-600 dark:text-amber-400' => $days > 0 && $days <= $subscription->expiryWarningThreshold(),
                                        'text-slate-400' => $days > $subscription->expiryWarningThreshold(),
                                    ])>
                                        {{ $days <= 0 ? 'Overdue' : $days.' day(s) left' }}
                                    </span>
                                @endif
                            @endif
                        </td>

                        <td class="td text-right tabular-nums text-slate-600 dark:text-slate-300">{{ $business->users_count }}</td>

                        <td class="td">
                            @if ($business->trashed())
                                <div class="flex items-center justify-end gap-1">
                                    <form method="POST" action="{{ route('admin.businesses.restore', $business) }}"
                                          data-confirm="Restore &quot;{{ $business->name }}&quot;? Its people can sign in again.">
                                        @csrf
                                        <button type="submit" class="btn btn-secondary">
                                            <x-icon name="refresh" class="h-4 w-4" /> Restore
                                        </button>
                                    </form>
                                    <a href="{{ route('admin.businesses.delete', $business) }}" class="btn btn-danger">
                                        <x-icon name="trash" class="h-4 w-4" /> Delete permanently
                                    </a>
                                </div>
                            @else
                            <div class="flex items-center justify-end gap-1">
                                <a href="{{ route('admin.businesses.overrides.index', $business) }}" class="btn btn-ghost !px-2" title="Feature &amp; quota overrides">
                                    <x-icon name="sliders" class="h-4 w-4" />
                                </a>
                                <a href="{{ route('admin.businesses.edit', $business) }}" class="btn btn-ghost !px-2" title="Edit">
                                    <x-icon name="pencil" class="h-4 w-4" />
                                </a>
                                @if ($business->isActive())
                                    <form method="POST" action="{{ route('admin.businesses.impersonate', $business) }}">
                                        @csrf
                                        <button type="submit" class="btn btn-ghost !px-2" title="Sign in as the owner">
                                            <x-icon name="user-check" class="h-4 w-4" />
                                        </button>
                                    </form>
                                @endif
                                <form method="POST" action="{{ route('admin.businesses.destroy', $business) }}"
                                      data-confirm="Archive &quot;{{ $business->name }}&quot;? Its people are signed out and cannot sign in until you restore it. Nothing is deleted.">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-ghost !px-2 text-rose-600 dark:text-rose-400" title="Archive (step 1 of deleting)">
                                        <x-icon name="archive" class="h-4 w-4" />
                                    </button>
                                </form>
                                <a href="{{ route('admin.businesses.show', $business) }}" class="btn btn-secondary !px-2" title="Open">
                                    <x-icon name="arrow-right" class="h-4 w-4" />
                                </a>
                            </div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td class="td py-10 text-center" colspan="7">
                            <x-icon name="building" class="mx-auto h-10 w-10 text-slate-300 dark:text-slate-600" />
                            <p class="mt-3 font-medium text-slate-700 dark:text-slate-300">No businesses match</p>
                            <p class="mt-1 text-sm text-slate-400">Adjust the filters, or onboard your first tenant.</p>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($businesses->hasPages())
        <div class="mt-4">{{ $businesses->links() }}</div>
    @endif

</x-layouts.admin>

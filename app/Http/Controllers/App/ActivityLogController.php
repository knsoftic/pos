<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditService;
use App\Support\Format;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * The shop's activity log — who did what, and when (#61, #177).
 *
 * ⚠️ This was sold on Professional, and the trail behind it has been written
 * from day one — logins, sales, voids, price changes, refunds, till counts.
 * There was simply no screen for the shop to read it. A feature sweep in the
 * browser found that, along with `audit.view` being checked nowhere.
 *
 * Read-only by construction: the trail is append-only, and nothing reachable
 * from here can change it.
 *
 * ⚠️ `audit_logs` has NO tenant scope of its own (operator events live there
 * too, with a null business), so every query here is pinned to the current
 * shop by hand. That one `where` is the whole tenancy boundary of this page.
 */
class ActivityLogController extends Controller
{
    public function index(Request $request, TenantContext $tenant): View
    {
        $filters = $request->validate([
            'user' => ['nullable', 'integer'],
            'area' => ['nullable', 'string', 'max:40', 'regex:/^[a-z_]+$/'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'q' => ['nullable', 'string', 'max:100'],
        ]) + ['user' => null, 'area' => null, 'from' => null, 'to' => null, 'q' => null];

        $businessId = $tenant->businessId();
        $zone = Format::timezone();

        $logs = AuditLog::query()
            ->where('business_id', $businessId)
            ->when($filters['user'], fn ($q, $id) => $q
                ->where('actor_type', AuditService::ACTOR_USER)
                ->where('actor_id', $id))
            ->when($filters['area'], fn ($q, $area) => $q->where('event', 'like', $area.'.%'))
            // The shop's own day, not UTC's — "today" at 1 am in Karachi is
            // still yesterday in UTC, and that is exactly when somebody looks.
            ->when($filters['from'], fn ($q, $from) => $q
                ->where('created_at', '>=', Carbon::parse($from, $zone)->startOfDay()->utc()))
            ->when($filters['to'], fn ($q, $to) => $q
                ->where('created_at', '<=', Carbon::parse($to, $zone)->endOfDay()->utc()))
            ->when($filters['q'], fn ($q, $term) => $q->where('description', 'like', '%'.addcslashes($term, '%_\\').'%'))
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        // Names for whoever appears on THIS page — one query, not one a row.
        // withTrashed: a cashier who has since left still did what they did.
        $names = User::query()->withTrashed()
            ->whereIn('id', $logs->getCollection()
                ->where('actor_type', AuditService::ACTOR_USER)
                ->pluck('actor_id')->unique()->filter())
            ->pluck('name', 'id');

        return view('app.activity.index', [
            'logs' => $logs,
            'names' => $names,
            'filters' => $filters,
            'people' => User::query()->withTrashed()->orderBy('name')->get(['id', 'name', 'deleted_at']),
            'areas' => $this->areas($businessId),
        ]);
    }

    /**
     * The kinds of thing this shop's trail actually holds — "Sale", "Product",
     * "Cash session" — taken from the events themselves, so the filter never
     * offers an area with nothing in it.
     *
     * @return array<string, string>
     */
    protected function areas(?int $businessId): array
    {
        return AuditLog::query()
            ->where('business_id', $businessId)
            ->distinct()
            ->pluck('event')
            ->map(fn (string $event) => Str::before($event, '.'))
            ->unique()
            ->sort()
            ->mapWithKeys(fn (string $area) => [$area => Str::headline($area)])
            ->all();
    }
}

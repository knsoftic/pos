<?php

namespace App\Http\Controllers\Admin;

use App\Enums\BillingCycle;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Plan;
use App\Services\AuditService;
use App\Services\Backup\GoogleDrive;
use App\Services\Backup\ShopRemover;
use App\Services\SubscriptionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Throwable;

/**
 * Bulk actions on /admin/businesses: tick shops, then suspend / activate /
 * archive / edit them together, or — from the Archived list — restore them or
 * delete them permanently.
 *
 * Each shop still goes through exactly what the single action does (the same
 * audit entries, SubscriptionService for plans, ShopRemover for the permanent
 * delete with its backup-first rule). Bulk only saves the clicking.
 *
 * ⚠️ THE TWO STEPS SURVIVE BULK. A live shop is never deleted from here: the
 * live list can only ARCHIVE, and only the Archived list offers "Delete
 * permanently" — which still shows what goes, takes the last copy of each shop
 * first, and wants a typed confirmation.
 */
class BusinessBulkController extends Controller
{
    public function __construct(
        protected AuditService $audit,
        protected SubscriptionService $subscriptions,
    ) {}

    public function status(Request $request): RedirectResponse
    {
        $request->validate(['status' => ['required', Rule::in([Business::STATUS_ACTIVE, Business::STATUS_SUSPENDED])]]);

        $changed = $this->setStatus($this->live($request), (string) $request->input('status'));

        return redirect()->route('admin.businesses.index')->with('success', sprintf(
            '%s %s.',
            $this->count($changed),
            $request->input('status') === Business::STATUS_SUSPENDED ? 'suspended — their users are signed out on their next request' : 'activated',
        ));
    }

    public function archive(Request $request): RedirectResponse
    {
        $shops = $this->live($request);

        foreach ($shops as $business) {
            $business->delete();
            $this->audit->log('business.archived', $business, "Business \"{$business->name}\" archived (bulk).");
        }

        return redirect()->route('admin.businesses.index')->with('success', sprintf(
            '%s archived. Restore them, or delete them permanently, from the Archived list.',
            $this->count($shops->count()),
        ));
    }

    public function restore(Request $request): RedirectResponse
    {
        $shops = $this->archived($request);

        foreach ($shops as $business) {
            $business->restore();
            $this->audit->log('business.restored', $business, "Business \"{$business->name}\" restored from the archive (bulk).");
        }

        return redirect()->route('admin.businesses.index', ['archived' => 1])->with('success', sprintf(
            '%s restored. Their people can sign in again.',
            $this->count($shops->count()),
        ));
    }

    /**
     * One edit for every ticked shop: account status, a move to another plan,
     * and / or extra days on the current subscription. Empty = keep as is.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['', Business::STATUS_ACTIVE, Business::STATUS_SUSPENDED])],
            'plan_id' => ['nullable', 'integer', 'exists:plans,id'],
            'billing_cycle' => ['nullable', 'required_with:plan_id', Rule::in(BillingCycle::values())],
            'extend_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);

        $status = (string) ($validated['status'] ?? '');
        $plan = isset($validated['plan_id']) ? Plan::findOrFail($validated['plan_id']) : null;
        $days = isset($validated['extend_days']) ? (int) $validated['extend_days'] : 0;

        if ($status === '' && $plan === null && $days === 0) {
            return back()->with('error', 'Nothing to change: choose at least one new value.');
        }

        $shops = $this->live($request);
        $done = [];
        $problems = [];

        if ($status !== '') {
            $done[] = sprintf('%s set to %s', $this->count($this->setStatus($shops, $status)), $status);
        }

        if ($plan !== null) {
            $cycle = BillingCycle::from($validated['billing_cycle']);
            $moved = 0;

            foreach ($shops as $business) {
                try {
                    // The days already paid for are carried over, as on the single form.
                    $this->subscriptions->changePlan($business, $plan, $cycle, ['credit_remaining_days' => true]);
                    $moved++;
                } catch (InvalidArgumentException $e) {
                    $problems[] = "{$business->name}: {$e->getMessage()}";
                }
            }

            $done[] = sprintf('%s moved to %s (%s)', $this->count($moved), $plan->name, $cycle->label());
        }

        if ($days > 0) {
            $extended = 0;

            foreach ($shops as $business) {
                try {
                    $subscription = $this->subscriptions->extend($business, $days, 'Bulk extend');

                    // A lifetime subscription has no end to push out.
                    if ($subscription?->ends_at !== null) {
                        $extended++;
                    } else {
                        $problems[] = "{$business->name}: never expires";
                    }
                } catch (InvalidArgumentException $e) {
                    $problems[] = "{$business->name}: {$e->getMessage()}";
                }
            }

            $done[] = sprintf('%s extended by %d day(s)', $this->count($extended), $days);
        }

        $redirect = redirect()->route('admin.businesses.index')->with('success', ucfirst(implode('; ', $done)).'.');

        return $problems === [] ? $redirect : $redirect->with('error', 'Not changed — '.implode(' · ', $problems));
    }

    /** What goes, shop by shop, before anything is deleted. */
    public function confirmDelete(Request $request, ShopRemover $remover, GoogleDrive $drive): View
    {
        $shops = $this->archived($request);

        return view('admin.businesses.bulk-delete', [
            'shops' => $shops->map(fn (Business $business) => [
                'business' => $business,
                'rows' => array_sum($remover->preview($business)),
            ]),
            'phrase' => $this->phrase($shops->count()),
            'driveConnected' => $drive->isConnected(),
            'driveAccount' => $drive->account(),
            'localPath' => rtrim((string) config('backup.destination.path'), '/').'/deleted-shops/',
        ]);
    }

    /**
     * Each shop through ShopRemover: its own last copy first, then its rows. A
     * shop whose backup fails is NOT deleted and the others carry on.
     */
    public function destroy(Request $request, ShopRemover $remover): RedirectResponse
    {
        $shops = $this->archived($request);
        $phrase = $this->phrase($shops->count());

        if (trim((string) $request->input('confirm_phrase')) !== $phrase) {
            throw ValidationException::withMessages([
                'confirm_phrase' => "Type {$phrase} exactly, in capitals.",
            ]);
        }

        // A backup per shop takes time; a list of them must not die half-way.
        @set_time_limit(0);

        $deleted = [];
        $failed = [];

        foreach ($shops as $business) {
            try {
                $remover->remove($business, (int) auth('admin')->id());
                $deleted[] = $business->name;
            } catch (Throwable $e) {
                report($e);
                $failed[] = "{$business->name}: {$e->getMessage()}";
            }
        }

        $redirect = redirect()->route('admin.businesses.index', ['archived' => 1]);

        if ($deleted !== []) {
            $redirect->with('success', sprintf(
                '%s deleted permanently (%s). The last copy of each is in %s.',
                $this->count(count($deleted)),
                implode(', ', $deleted),
                rtrim((string) config('backup.destination.path'), '/').'/deleted-shops/',
            ));
        }

        return $failed === [] ? $redirect : $redirect->with('error', 'Not deleted — '.implode(' · ', $failed));
    }

    // ------------------------------------------------------------------ helpers

    /** @return Collection<int, Business> */
    protected function live(Request $request): Collection
    {
        return $this->pick(Business::query(), $request);
    }

    /** @return Collection<int, Business> */
    protected function archived(Request $request): Collection
    {
        return $this->pick(Business::onlyTrashed(), $request);
    }

    /**
     * @return Collection<int, Business>
     *
     * @throws ValidationException
     */
    protected function pick(Builder $query, Request $request): Collection
    {
        $request->validate([
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['integer'],
        ], ['ids.required' => 'Tick at least one business first.']);

        $shops = $query->whereIn('id', array_map('intval', $request->input('ids')))->orderBy('name')->get();

        if ($shops->isEmpty()) {
            throw ValidationException::withMessages(['ids' => 'None of the ticked businesses are in this list any more.']);
        }

        return $shops;
    }

    /** @param  Collection<int, Business>  $shops */
    protected function setStatus(Collection $shops, string $status): int
    {
        $changed = 0;

        foreach ($shops as $business) {
            if ($business->status === $status) {
                continue;
            }

            $business->status = $status;
            $business->save();
            $changed++;

            $status === Business::STATUS_SUSPENDED
                ? $this->audit->log('business.suspended', $business, 'Business suspended (bulk).')
                : $this->audit->log('business.activated', $business, 'Business reactivated (bulk).');
        }

        return $changed;
    }

    /** What the operator types to delete N shops: deliberate, and not the same twice. */
    protected function phrase(int $count): string
    {
        return "DELETE {$count} ".($count === 1 ? 'SHOP' : 'SHOPS');
    }

    protected function count(int $n): string
    {
        return number_format($n).' '.Str::plural('business', $n);
    }
}

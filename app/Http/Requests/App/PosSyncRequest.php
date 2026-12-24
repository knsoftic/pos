<?php

namespace App\Http\Requests\App;

use App\Models\Sale;
use App\Support\PermissionRegistry;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A batch of sales a till rang up with no connection (#pos.offline_mode).
 *
 * ================= WHY A BATCH AND NOT ONE AT A TIME =================
 * A shop offline all afternoon comes back with thirty sales. Thirty separate
 * requests over a connection that has just returned — and which may go again
 * mid-way — is thirty chances to be interrupted. One request, each sale
 * answered for individually, lets the till know exactly which ones landed.
 *
 * ⚠️ AND THE BATCH IS NOT ALL-OR-NOTHING, which is the opposite of the Excel
 * import and deliberately so. There, a half-applied file leaves a catalogue
 * nobody can reason about. Here, every sale is a SEPARATE event that already
 * happened and whose money is already in the drawer — refusing the other
 * twenty-nine because one has a deleted product in it would be throwing away
 * a day's takings over one line.
 *
 * So each is attempted on its own, and the reply says what happened to each.
 */
class PosSyncRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        // ⚠️ Both: the plan must include offline selling AND this person must
        // be the one allowed to do it. PermissionService checks the feature as
        // part of the permission, so this one call is both.
        return $user !== null && $user->can(PermissionRegistry::POS_OFFLINE);
    }

    public function rules(): array
    {
        return [
            'sales' => ['required', 'array', 'min:1', 'max:200'],

            // ⚠️ REQUIRED, not nullable. The key is the only thing that makes
            // a resend safe, and a till that queued a sale without one cannot
            // be told apart from a till ringing the same basket twice.
            'sales.*.idempotency_key' => ['required', 'string', 'max:64'],

            'sales.*.offline_invoice_no' => ['required', 'string', 'max:40'],
            'sales.*.sold_at' => ['required', 'date'],
            'sales.*.customer_id' => ['nullable', 'integer'],
            'sales.*.notes' => ['nullable', 'string', 'max:500'],

            'sales.*.lines' => ['required', 'array', 'min:1'],
            'sales.*.lines.*.product_id' => ['required', 'integer'],
            'sales.*.lines.*.quantity' => ['required', 'numeric', 'min:0.0001'],

            'sales.*.payments' => ['array'],
            'sales.*.payments.*.method' => ['required_with:sales.*.payments', 'string', 'max:40'],
            'sales.*.payments.*.amount' => ['required_with:sales.*.payments', 'numeric', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'sales.*.idempotency_key.required' => 'Every queued sale needs its key, or it cannot be sent twice safely.',
            'sales.max' => 'Send at most 200 sales at a time.',
        ];
    }

    /**
     * The queued sales, with the ones already on file marked.
     *
     * ⚠️ Looked up BEFORE anything is written. A till whose connection dropped
     * half way through sending will send the whole queue again — that is the
     * right thing for it to do, and the server has to recognise the ones it
     * already has rather than ringing them up a second time.
     *
     * @return list<array<string, mixed>>
     */
    public function queued(): array
    {
        $rows = array_values((array) $this->input('sales', []));

        $known = Sale::query()
            ->whereIn('idempotency_key', array_filter(array_column($rows, 'idempotency_key')))
            ->pluck('invoice_no', 'idempotency_key');

        foreach ($rows as $i => $row) {
            $rows[$i]['__already'] = $known[$row['idempotency_key'] ?? ''] ?? null;
        }

        return $rows;
    }
}

<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Sale;
use App\Support\Format;
use App\Support\TenantContext;
use App\Support\WhatsApp;

/**
 * The two messages a shop here actually sends: a receipt, and a reminder that
 * money is owed (#customers.whatsapp).
 *
 * ================= WHY WHATSAPP AND NOT SMS OR EMAIL =================
 * A kiryana customer has WhatsApp and reads it. The same person's email is
 * either unused or does not exist, and an SMS costs money per send and needs a
 * gateway account the shop has to open and top up. The shop is already sending
 * these messages by hand; this writes them.
 *
 * ⚠️ AND NOTHING HERE SENDS ANYTHING. Each method returns a wa.me LINK. The
 * shopkeeper's own WhatsApp opens with the text ready and they press send. See
 * {@see WhatsApp} for why that limit is deliberate rather than a shortcut.
 *
 * ================= WHAT THE MESSAGES MAY NOT DO =================
 * ⚠️ NO PRESSURE, NO SHAME, NO THREATS. A reminder goes to somebody who buys
 * here every week and will keep buying here. "Aap ka baqaya Rs 2,400 hai" is a
 * fact and reads as one. Anything sharper is written in the shop's name, lands
 * on a neighbour's phone, and costs the shop a customer — and the shop cannot
 * take it back, because WhatsApp messages are not ours to unsend.
 *
 * ⚠️ AND NO ITEM LIST ON A REMINDER. What somebody bought is their business;
 * a balance is between the two of them. A line-by-line history arriving
 * unasked, on a phone other people pick up, is a disclosure the shop never
 * meant to make.
 */
class CustomerMessageService
{
    public function __construct(protected TenantContext $tenant) {}

    /**
     * "Here is your receipt."
     *
     * Totals only, and the invoice number. The shop hands over a printed
     * receipt with the items on it; this is the copy that survives the walk
     * home, and it has to stay short enough to read on a phone.
     */
    public function receiptLink(Sale $sale): ?string
    {
        $customer = $sale->customer;

        if ($customer === null) {
            return null;
        }

        $shop = $this->tenant->business()?->name;
        $lines = [
            $shop,
            '',
            'Invoice: '.$sale->invoice_number,
            'Date: '.Format::date($sale->sold_at ?? $sale->created_at),
            'Total: '.Format::money($sale->total, true),
        ];

        $paid = round((float) $sale->paid_total, 2);
        $due = round((float) $sale->due_amount, 2);

        if ($due > 0) {
            // Said plainly on the receipt itself, so the reminder later is not
            // the first the customer hears of it.
            $lines[] = 'Paid: '.Format::money($paid, true);
            $lines[] = 'Remaining: '.Format::money($due, true);
        }

        $lines[] = '';
        $lines[] = 'Shukriya.';

        return WhatsApp::link($customer->phone, $lines);
    }

    /**
     * "This is what is outstanding."
     *
     * Null when they owe nothing — a reminder sent to somebody who has already
     * paid is the fastest way to teach a customer to ignore these.
     */
    public function reminderLink(Customer $customer): ?string
    {
        $owed = $customer->owesUs();

        if ($owed <= 0) {
            return null;
        }

        $shop = $this->tenant->business()?->name;

        return WhatsApp::link($customer->phone, [
            $shop,
            '',
            'Assalam-o-Alaikum '.$customer->name.',',
            '',
            'Aap ka baqaya: '.Format::money($owed, true),
            'Tareekh: '.Format::date(now()),
            '',
            'Jab aasani ho, bhej dijiye ga. Shukriya.',
        ]);
    }

    /** "Payment received" — the half that stops arguments before they start. */
    public function receivedLink(Customer $customer, float $amount): ?string
    {
        $shop = $this->tenant->business()?->name;
        $remaining = $customer->owesUs();

        $lines = [
            $shop,
            '',
            'Shukriya '.$customer->name.'.',
            '',
            'Mila: '.Format::money($amount, true),
            'Tareekh: '.Format::date(now()),
        ];

        $lines[] = $remaining > 0
            ? 'Baqaya: '.Format::money($remaining, true)
            : 'Hisaab poora ho gaya.';

        return WhatsApp::link($customer->phone, $lines);
    }
}

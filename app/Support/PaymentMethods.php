<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * The shop's ways of being paid — one list, one spelling (#7, #7b).
 *
 * ⚠️ There used to be TWO lists. The till, expenses and other income read the
 * shop's own `pos.payment_methods`; customer payments, supplier payments and
 * purchases read `subscription.payment_methods` — the OPERATOR's list of how
 * shops pay for their subscription. So Easypaisa appeared on a purchase but
 * not at the till, and an operator tidying up their own billing options would
 * have silently changed what every shop's supplier form accepted.
 *
 * Now every shop screen reads the shop's list (which the owner can edit under
 * Settings → Payment), and the operator's list is the operator's alone.
 *
 * Names are spelled the way the brands spell them. `Str::headline('jazzcash')`
 * gives "Jazzcash", which is nobody's name for it.
 */
final class PaymentMethods
{
    /** @var array<string, string> */
    public const LABELS = [
        'cash' => 'Cash',
        'card' => 'Card',
        'bank_transfer' => 'Bank transfer',
        'jazzcash' => 'JazzCash',
        'easypaisa' => 'Easypaisa',
        'qr' => 'QR',
        'cheque' => 'Cheque',
        'credit' => 'Credit',
        'other' => 'Other',
    ];

    /** Every method the till takes, `credit` included. @return list<string> */
    public static function till(): array
    {
        return array_values(array_filter(array_map(
            fn ($m) => trim((string) $m),
            (array) config('pos.payment_methods', []),
        )));
    }

    /**
     * Ways money actually changes hands — the till's list without `credit`,
     * which charges an account rather than taking money and so means nothing
     * on a supplier payment or an expense.
     *
     * @return list<string>
     */
    public static function money(): array
    {
        return array_values(array_filter(
            self::till(),
            fn (string $method) => $method !== config('pos.credit_method', 'credit'),
        ));
    }

    public static function label(?string $method): string
    {
        if ($method === null || $method === '') {
            return '—';
        }

        return self::LABELS[strtolower($method)] ?? Str::headline($method);
    }

    /** @param  list<string>  $methods  @return array<string, string> */
    public static function labels(array $methods): array
    {
        $out = [];

        foreach ($methods as $method) {
            $out[$method] = self::label($method);
        }

        return $out;
    }
}

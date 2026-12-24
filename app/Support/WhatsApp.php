<?php

namespace App\Support;

/**
 * Builds a wa.me link that opens WhatsApp with the message already typed.
 *
 * ================= WHAT THIS IS AND IS NOT =================
 * ⚠️ NOTHING IS SENT FROM THE SERVER. There is no WhatsApp Business API here,
 * no token, no per-message cost and no approved template. The link opens
 * WhatsApp ON THE SHOPKEEPER'S OWN DEVICE, addressed to the customer, with the
 * text prefilled — and they press send.
 *
 * That limit is also the point. A shop here already runs on WhatsApp: the
 * receipt and the udhaar reminder go out on it whether software helps or not.
 * This takes the typing away without taking the sending away, so nothing can
 * be sent in a shop's name that the shop did not look at first.
 *
 * Every screen that offers this must say so, or a shop closes the tab believing
 * a reminder went out and waits on a reply to a message nobody received.
 *
 * ================= THE PHONE NUMBER IS THE HARD PART =================
 * wa.me wants digits only, with a country code and no `+`. Shops do not store
 * numbers that way. In Pakistan a customer's number is written `0300-1234567`,
 * `0300 1234567`, `+92 300 1234567`, `92-300-1234567` — all the same person.
 *
 * Hand `0300-1234567` to wa.me unchanged and it opens a chat with nobody, or
 * worse with a stranger in another country whose number happens to match. The
 * shopkeeper sees WhatsApp open and assumes it worked.
 *
 * So the leading zero is traded for the shop's dialling code, and a number that
 * cannot be read confidently returns null — no button at all beats a button
 * that opens the wrong conversation.
 */
final class WhatsApp
{
    /** Shorter than this is not a phone number, longer is not one either. */
    private const MIN_DIGITS = 7;

    private const MAX_DIGITS = 15;   // E.164's own ceiling.

    /**
     * A phone number as wa.me wants it, or null when it cannot be trusted.
     *
     * @param  string|null  $dialCode  the shop's country code, digits only
     */
    public static function number(?string $phone, ?string $dialCode = null): ?string
    {
        $raw = trim((string) $phone);

        if ($raw === '') {
            return null;
        }

        $plus = str_starts_with($raw, '+') || str_starts_with($raw, '00');
        $digits = preg_replace('/\D/', '', $raw) ?? '';

        if ($digits === '') {
            return null;
        }

        // "0092300…" is the old way of writing "+92 300…".
        if (str_starts_with($raw, '00')) {
            $digits = substr($digits, 2);
        }

        $dialCode = preg_replace('/\D/', '', (string) ($dialCode ?? config('format.dial_code', '92'))) ?: '92';

        if (! $plus) {
            /*
             | ⚠️ A LEADING ZERO IS A TRUNK PREFIX, NOT PART OF THE NUMBER.
             | `0300…` means "dial 300… inside this country". Sent to wa.me as
             | 0300… it is simply wrong; replaced with the dialling code it is
             | the number the customer actually has.
             */
            if (str_starts_with($digits, '0')) {
                $digits = $dialCode.ltrim($digits, '0');
            } elseif (! str_starts_with($digits, $dialCode)) {
                // A bare local number, written without its zero.
                $digits = $dialCode.$digits;
            }
        }

        $length = strlen($digits);

        return ($length >= self::MIN_DIGITS && $length <= self::MAX_DIGITS) ? $digits : null;
    }

    /**
     * The full link, or null when there is nobody to send it to.
     *
     * @param  list<string>  $lines
     */
    public static function link(?string $phone, array $lines, ?string $dialCode = null): ?string
    {
        $number = self::number($phone, $dialCode);

        if ($number === null) {
            return null;
        }

        // Blank lines are kept: a wall of text is not read, and the shop is
        // about to send this to a customer under its own name.
        $text = implode("\n", array_map(fn ($line) => rtrim((string) $line), $lines));

        return 'https://wa.me/'.$number.'?text='.rawurlencode(trim($text, "\n"));
    }
}

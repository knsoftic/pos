<?php

namespace Tests\Feature\Customers;

use App\Support\WhatsApp;
use Tests\TestCase;

/**
 * Turning a phone number as a shop writes it into one WhatsApp will open.
 *
 * ================= WHY THIS IS THE RISKY PART =================
 * ⚠️ A WRONG NUMBER DOES NOT LOOK WRONG. WhatsApp opens, a chat appears, the
 * shopkeeper presses send — and a receipt with a customer's name and what they
 * owe lands on a stranger's phone, possibly in another country. Nobody finds
 * out, because from the shop's side it looked exactly like success.
 *
 * So the rule is: produce a number only when it can be read confidently, and
 * null otherwise. No button at all beats a button that opens the wrong chat.
 */
class WhatsAppMessageTest extends TestCase
{
    public static function numbers(): array
    {
        return [
            // ⚠️ THE ONE THAT MATTERS. A leading zero is a trunk prefix -- "dial
            // 300… inside this country" -- not part of the number. Sent to
            // wa.me unchanged it reaches nobody, or somebody else.
            'local, dashed' => ['0300-1234567', '923001234567'],
            'local, spaced' => ['0300 1234567', '923001234567'],
            'local, bare' => ['03001234567', '923001234567'],

            // Already international, in the several ways people write it.
            'plus and spaces' => ['+92 300 1234567', '923001234567'],
            'plus, no spaces' => ['+923001234567', '923001234567'],
            'double zero' => ['0092 300 1234567', '923001234567'],
            'country code, no plus' => ['92-300-1234567', '923001234567'],

            // Written without its zero, as people do when speaking it aloud.
            'bare local, no zero' => ['3001234567', '923001234567'],

            // Nothing usable.
            'empty' => ['', null],
            'null' => [null, null],
            'letters only' => ['call the shop', null],
            'too short' => ['123', null],
            'far too long' => ['0300123456789012345', null],
        ];
    }

    /** @dataProvider numbers */
    public function test_a_number_is_normalised_or_refused(?string $input, ?string $expected): void
    {
        $this->assertSame($expected, WhatsApp::number($input, '92'));
    }

    public function test_the_dialling_code_follows_the_shop_not_the_code(): void
    {
        // ⚠️ Hardcoding 92 would send every Gulf shop's receipts to Pakistan.
        // The code is a setting because the shop knows its own country.
        $this->assertSame('971501234567', WhatsApp::number('050-1234567', '971'));
        $this->assertSame('8801712345678', WhatsApp::number('01712-345678', '880'));
    }

    public function test_an_international_number_keeps_its_own_country(): void
    {
        // A customer abroad, stored with a +, must not have the shop's code
        // bolted onto the front of a number that already has one.
        $this->assertSame('971501234567', WhatsApp::number('+971 50 1234567', '92'));
    }

    public function test_the_link_carries_the_message_and_the_line_breaks(): void
    {
        $link = WhatsApp::link('0300-1234567', ['Rahat Kiryana', '', 'Baqaya: Rs 2,400'], '92');

        $this->assertStringStartsWith('https://wa.me/923001234567?text=', $link);

        $text = rawurldecode(substr($link, strpos($link, 'text=') + 5));

        $this->assertSame("Rahat Kiryana\n\nBaqaya: Rs 2,400", $text);
    }

    public function test_no_number_means_no_link_rather_than_a_broken_one(): void
    {
        $this->assertNull(WhatsApp::link(null, ['Anything'], '92'));
        $this->assertNull(WhatsApp::link('not a phone', ['Anything'], '92'));
    }
}

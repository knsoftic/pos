<?php

namespace App\Services;

use App\Support\Format;
use App\Support\ReportRegistry;
use Illuminate\Support\Carbon;

/**
 * The little assistant behind the floating button (#chat).
 *
 * ================= WHY IT ASKS INSTEAD OF LISTENING =================
 * ⚠️ There is NO language model here, and that is a design decision rather
 * than a limitation we are apologising for.
 *
 * A free-text box would need one: an API key, a price per message, a
 * connection, and — the part that matters most — the shop's own figures
 * leaving this server for somebody else's. For "aaj ki sale kitni hui" that is
 * a great deal of machinery to answer a question we already answer thirty
 * different ways in Reports.
 *
 * So the assistant offers the questions instead of guessing at them. It cannot
 * misunderstand, it costs nothing, it works on the shop's own connection, and
 * no figure goes anywhere. The questions are written in Roman Urdu because
 * that is what the shopkeeper reading them actually speaks.
 *
 * ================= THE ANSWERS ARE THE REPORTS =================
 * Every figure comes from {@see ReportService}, the same code that draws the
 * screen. ⚠️ Nothing here computes a total of its own — a second definition of
 * "today's sale" that drifts from the first is how a shop ends up with two
 * numbers and no idea which to believe.
 *
 * ================= WHO SEES IT =================
 * ⚠️ THE BUSINESS OWNER, AND NOBODY ELSE. Not a permission, not a role — the
 * owner specifically. The whole permission system exists so a cashier cannot
 * see cost or profit, and a chat window that answered "aaj ka profit kitna
 * hua" would be the one door left open in a house with every other lock fitted.
 * The owner already sees all of this; the assistant only saves them the
 * clicking.
 */
class ShopAssistantService
{
    public function __construct(protected ReportService $reports) {}

    /**
     * The questions, in the order a shopkeeper would think of them.
     *
     * Kept short on purpose. Twenty buttons is a menu; six is an answer.
     *
     * @return list<array<string, string>>
     */
    public function questions(): array
    {
        return [
            ['id' => 'sales_today', 'label' => 'Aaj ki sale kitni hui?'],
            ['id' => 'sales_month', 'label' => 'Is mahine ki sale kitni hai?'],
            ['id' => 'sales_counter', 'label' => 'Kis counter se kitni sale hui?'],
            ['id' => 'profit_month', 'label' => 'Is mahine ka profit kitna hai?'],
            ['id' => 'stock_value', 'label' => 'Stock mein kitne ka maal para hai?'],
            ['id' => 'low_stock', 'label' => 'Kon si cheez khatam hone wali hai?'],
            ['id' => 'udhaar', 'label' => 'Kis customer ne kitna dena hai?'],
            ['id' => 'top_products', 'label' => 'Sab se zyada kya bik raha hai?'],
        ];
    }

    /** The opening line, before anything is asked. */
    public function greeting(?string $shop): array
    {
        return [
            'text' => "Assalam-o-Alaikum. Main {$shop} ka hisaab dekh kar bata sakta hoon.\n\n"
                .'Neeche se koi sawal chunein — jawab foran mil jayega, aur poori report ka link bhi.',
            'questions' => $this->questions(),
        ];
    }

    /**
     * Answer one question.
     *
     * ⚠️ Returns null for anything not on the list. The id comes from the
     * browser, and a browser can send whatever it likes — an unknown id is
     * answered with "I do not know that one", never by guessing at a report.
     *
     * @return array{text: string, report?: string, filters?: array<string, string>}|null
     */
    public function answer(string $id): ?array
    {
        return match ($id) {
            'sales_today' => $this->salesBetween(now()->startOfDay(), now(), 'Aaj'),
            'sales_month' => $this->salesBetween(now()->startOfMonth(), now(), 'Is mahine'),
            'sales_counter' => $this->byCounter(),
            'profit_month' => $this->profit(),
            'stock_value' => $this->stockValue(),
            'low_stock' => $this->lowStock(),
            'udhaar' => $this->outstanding(),
            'top_products' => $this->topProducts(),
            default => null,
        };
    }

    // ------------------------------------------------------------- answers

    protected function salesBetween(Carbon $from, Carbon $to, string $label): array
    {
        $report = $this->report(ReportRegistry::SALES_SUMMARY, $from, $to);
        $totals = $report['totals'] ?? [];

        $amount = (float) ($totals['total'] ?? 0);
        $count = (int) ($totals['sales'] ?? $report['rows']->count());

        if ($amount <= 0) {
            return [
                'text' => "{$label} abhi tak koi sale nahi hui.",
                'report' => ReportRegistry::SALES_SUMMARY,
                'filters' => $this->range($from, $to),
            ];
        }

        return [
            'text' => "{$label} **".Format::money($amount, true).'** ki sale hui'
                .($count > 0 ? ", {$count} bill." : '.'),
            'report' => ReportRegistry::SALES_SUMMARY,
            'filters' => $this->range($from, $to),
        ];
    }

    protected function byCounter(): array
    {
        $from = now()->startOfDay();
        $report = $this->report(ReportRegistry::SALES_BY_COUNTER, $from, now());

        if ($report['rows']->isEmpty()) {
            return [
                'text' => 'Aaj abhi tak kisi counter se sale nahi hui.',
                'report' => ReportRegistry::SALES_BY_COUNTER,
                'filters' => $this->range($from, now()),
            ];
        }

        $lines = $report['rows']->take(6)->map(
            fn (array $row) => '• '.($row['name'] ?? '—').' — '.Format::money($row['total'] ?? 0, true),
        )->implode("\n");

        return [
            'text' => "Aaj counter ke hisaab se:\n\n".$lines,
            'report' => ReportRegistry::SALES_BY_COUNTER,
            'filters' => $this->range($from, now()),
        ];
    }

    protected function profit(): array
    {
        $from = now()->startOfMonth();
        $report = $this->report(ReportRegistry::PROFIT_SUMMARY, $from, now());
        $totals = $report['totals'] ?? [];

        $profit = (float) ($totals['profit'] ?? 0);

        /*
         | ⚠️ A LOSS IS SAID AS A LOSS. Writing "profit: -4,200" and leaving the
         | shopkeeper to notice the minus sign is how a bad month gets read as
         | a good one at a glance.
         */
        $text = $profit < 0
            ? 'Is mahine abhi tak **'.Format::money(abs($profit), true).'** ka nuqsan hai.'
            : 'Is mahine ka profit **'.Format::money($profit, true).'** hai.';

        return [
            'text' => $text."\n\nYe becha hua maal hai — jo shelf par para hai wo is mein nahi.",
            'report' => ReportRegistry::PROFIT_SUMMARY,
            'filters' => $this->range($from, now()),
        ];
    }

    protected function stockValue(): array
    {
        $report = $this->report(ReportRegistry::INVENTORY_VALUATION);
        $totals = $report['totals'] ?? [];

        $cost = (float) ($totals['value'] ?? 0);
        $retail = (float) ($totals['retail'] ?? 0);

        return [
            'text' => 'Shelf par **'.Format::money($cost, true)."** ka maal para hai.\n\n"
                .'Aaj ke price par ye **'.Format::money($retail, true).'** ka bikega.',
            'report' => ReportRegistry::INVENTORY_VALUATION,
        ];
    }

    protected function lowStock(): array
    {
        $report = $this->report(ReportRegistry::INVENTORY_LOW_STOCK);

        if ($report['rows']->isEmpty()) {
            return [
                'text' => 'Abhi koi cheez alert level se neeche nahi hai.',
                'report' => ReportRegistry::INVENTORY_LOW_STOCK,
            ];
        }

        $lines = $report['rows']->take(8)->map(
            fn (array $row) => '• '.($row['name'] ?? '—').' — '.Format::quantity($row['quantity'] ?? 0).' bachi',
        )->implode("\n");

        $more = $report['rows']->count() - 8;

        return [
            'text' => $report['rows']->count()." cheezein khatam hone wali hain:\n\n".$lines
                .($more > 0 ? "\n\n…aur {$more} aur." : ''),
            'report' => ReportRegistry::INVENTORY_LOW_STOCK,
        ];
    }

    protected function outstanding(): array
    {
        $report = $this->report(ReportRegistry::CUSTOMERS_OUTSTANDING);

        if ($report['rows']->isEmpty()) {
            return [
                'text' => 'Kisi customer par koi udhaar baqi nahi.',
                'report' => ReportRegistry::CUSTOMERS_OUTSTANDING,
            ];
        }

        $total = (float) (($report['totals'] ?? [])['balance'] ?? 0);

        $lines = $report['rows']->take(6)->map(
            fn (array $row) => '• '.($row['name'] ?? '—').' — '.Format::money($row['balance'] ?? 0, true),
        )->implode("\n");

        return [
            'text' => 'Kul udhaar **'.Format::money($total, true)."** hai.\n\n".$lines,
            'report' => ReportRegistry::CUSTOMERS_OUTSTANDING,
        ];
    }

    protected function topProducts(): array
    {
        $from = now()->startOfMonth();
        $report = $this->report(ReportRegistry::SALES_BY_PRODUCT, $from, now());

        if ($report['rows']->isEmpty()) {
            return [
                'text' => 'Is mahine abhi tak kuch nahi bika.',
                'report' => ReportRegistry::SALES_BY_PRODUCT,
                'filters' => $this->range($from, now()),
            ];
        }

        $lines = $report['rows']->take(6)->map(
            fn (array $row) => '• '.($row['name'] ?? '—').' — '.Format::money($row['total'] ?? 0, true),
        )->implode("\n");

        return [
            'text' => "Is mahine sab se zyada ye bika:\n\n".$lines,
            'report' => ReportRegistry::SALES_BY_PRODUCT,
            'filters' => $this->range($from, now()),
        ];
    }

    // ----------------------------------------------------------- internals

    /**
     * ⚠️ Through ReportService, always. It applies the plan's feature gate and
     * the tenant scope on the way — so a question about a report the shop's
     * plan does not include is refused there, by the same code that refuses
     * the screen, rather than quietly answered here.
     *
     * @return array<string, mixed>
     */
    protected function report(string $key, ?Carbon $from = null, ?Carbon $to = null): array
    {
        return $this->reports->build($key, $from === null ? [] : $this->range($from, $to ?? now()));
    }

    /** @return array<string, string> */
    protected function range(Carbon $from, Carbon $to): array
    {
        return ['from' => $from->toDateString(), 'to' => $to->toDateString()];
    }
}

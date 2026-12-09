<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Owner 09-12 23:41 / 23:46: the Expenses screen's own filters come from the back end with their counts. */
class ExpenseFiltersTest extends TestCase
{
    public function test_expenses_filter_by_category_bank_status_amount_and_words_with_counts(): void
    {
        $fin = $this->makeUser('FINANCE');
        $this->actingAs($fin);
        $bank = $this->postJson('/api/bank', ['bank_name' => 'Bank One', 'account_label' => 'Main 1234', 'currency' => 'GBP'])->assertOk()->json('id');
        $other = $this->postJson('/api/bank', ['bank_name' => 'Bank Two', 'account_label' => 'Card', 'currency' => 'GBP'])->assertOk()->json('id');
        $this->postJson('/api/expenses', ['bank' => $bank, 'category' => 'OFFICE', 'amount' => 8, 'date' => '2026-08-10', 'note' => 'Paper rolls'])->assertOk();
        $this->postJson('/api/expenses', ['bank' => $bank, 'category' => 'OFFICE', 'amount' => 30, 'date' => '2026-08-11', 'note' => 'Ink'])->assertOk();
        $this->postJson('/api/expenses', ['bank' => $other, 'category' => 'SOFTWARE', 'amount' => 45, 'date' => '2026-08-12', 'note' => 'Label software'])->assertOk();

        $all = $this->getJson('/api/expenses?month=2026-08')->assertOk()->json();
        $this->assertCount(3, $all['rows']);
        $opt = fn (array $d, string $k) => collect($d['filters'])->firstWhere('key', $k)['options'];
        $this->assertSame([['OFFICE', 2], ['SOFTWARE', 1]], array_map(fn ($o) => [$o[0], $o[2]], $opt($all, 'category')));
        $this->assertSame(['Card', 'Main 1234'], array_column($opt($all, 'bank'), 1));
        $this->assertSame(['Under 10', '10 – 50'], array_column($opt($all, 'amount'), 1));

        $off = $this->getJson('/api/expenses?month=2026-08&category=OFFICE')->json();
        $this->assertSame([38.0, 2], [(float) $off['total'], count($off['rows'])], 'the total follows the filter');
        $this->assertSame([['OFFICE', 2], ['SOFTWARE', 1]], array_map(fn ($o) => [$o[0], $o[2]], $opt($off, 'category')), 'a filter counts under the others, not under itself');
        $this->assertSame([2], array_column($opt($off, 'bank'), 2));

        $this->assertSame(['Label software'], array_column($this->getJson('/api/expenses?month=2026-08&q=software+label')->json('rows'), 'note'), 'every word, any order');
        $this->assertSame(['Label software', 'Ink'], array_column($this->getJson('/api/expenses?month=2026-08&amount=10-50')->json('rows'), 'note'));
        $this->assertSame(['Label software'], array_column($this->getJson('/api/expenses?month=2026-08&amount=0-10,10-50&category=SOFTWARE&bank=' . $other . ',' . $bank)->json('rows'), 'note'));
        $this->assertCount(3, $this->getJson('/api/expenses?month=2026-08&status=BOOKED')->json('rows'));
    }
}

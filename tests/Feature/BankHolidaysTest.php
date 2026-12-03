<?php

namespace Tests\Feature;

use App\Services\BankHolidays;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** MR-1434: the UK bank holidays come into the working-day calendar from gov.uk; a day already there is kept. */
class BankHolidaysTest extends TestCase
{
    public function test_holidays_come_in_once_and_typed_days_stay(): void
    {
        $y = (int) date('Y'); $gb = BankHolidays::country() ?: (int) DB::table('cat_country')->insertGetId(RecordService::fillNotNull('cat_country', ['country_name' => 'United Kingdom', 'iso_code' => 'GB', 'iso3' => 'GBR', 'f_active' => 1]));
        DB::table('cal_non_working_days')->where('fk_id_country', $gb)->delete();
        DB::table('cal_non_working_days')->insert(RecordService::fillNotNull('cal_non_working_days', ['fk_id_country' => $gb, 'fk_id_ent' => 0, 'd_day' => "$y-12-25", 'name' => 'Typed by hand']));
        $json = json_encode(['england-and-wales' => ['division' => 'england-and-wales', 'events' => [['title' => 'Old one', 'date' => ($y - 1) . '-12-26'], ['title' => 'Christmas Day', 'date' => "$y-12-25"], ['title' => 'Boxing Day', 'date' => "$y-12-28"], ['title' => 'New Year’s Day', 'date' => ($y + 1) . '-01-01'], ['title' => 'bad', 'date' => 'soon']]],
            'scotland' => ['events' => [['title' => '2nd January', 'date' => ($y + 1) . '-01-02']]]]);
        $r = BankHolidays::pull($json); $this->assertSame([true, 2, 1], [$r['ok'], $r['new'], $r['kept']]); $this->assertSame([true, 0, 3], array_values(array_intersect_key(BankHolidays::pull($json), ['ok' => 1, 'new' => 1, 'kept' => 1])));
        $this->assertSame('Typed by hand', DB::table('cal_non_working_days')->where('fk_id_country', $gb)->where('d_day', "$y-12-25")->value('name')); $this->assertSame(0, DB::table('cal_non_working_days')->where('d_day', ($y - 1) . '-12-26')->count(), 'past years are not brought in');
        $this->assertSame(1, BankHolidays::pull($json, 'scotland')['new']); $this->assertFalse(BankHolidays::pull('{}')['ok']);
    }
}

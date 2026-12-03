<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Register MR-1434 (the bank-holiday calendar existed but was empty): the UK bank holidays come in by themselves from the government's own list
 * (gov.uk, no key), this year and the next ones it publishes. They go into the one calendar every working-day count reads (dispatch-by dates, due dates).
 * A day typed by hand stays; a day already there is not written twice. Other countries are still typed on the calendar page.
 */
class BankHolidays
{
    public const URL = 'https://www.gov.uk/bank-holidays.json';
    public const DIVISIONS = ['england-and-wales' => 'England and Wales', 'scotland' => 'Scotland', 'northern-ireland' => 'Northern Ireland'];

    public static function country(): ?int
    {
        return ($id = DB::table('cat_country')->where(fn ($w) => $w->whereIn('iso_code', ['GB', 'UK'])->orWhere('iso3', 'GBR')->orWhere('country_name', 'United Kingdom'))->orderBy('id')->value('id')) ? (int) $id : null;
    }

    /** $json = the feed (for tests); otherwise it is fetched. */
    public static function pull(?string $json = null, ?string $division = null): array
    {
        $division = isset(self::DIVISIONS[$division ?? '']) ? $division : (string) (Settings::get('BANK_HOLIDAY_DIVISION', null, 'england-and-wales') ?: 'england-and-wales'); if (! isset(self::DIVISIONS[$division])) $division = 'england-and-wales';
        $c = self::country(); if (! $c) return ['ok' => false, 'error' => 'The country United Kingdom is not in the country list.'];
        try { $json ??= (string) Http::timeout(20)->retry(2, 2000)->get(self::URL)->throw()->body(); } catch (\Throwable $e) { return ['ok' => false, 'error' => 'gov.uk could not be reached: ' . mb_substr($e->getMessage(), 0, 120)]; }
        $ev = json_decode($json, true)[$division]['events'] ?? null; if (! is_array($ev) || ! $ev) return ['ok' => false, 'error' => 'The list from gov.uk could not be read.'];
        $new = 0; $have = 0; $from = date('Y') . '-01-01';
        foreach ($ev as $e) { $d = (string) ($e['date'] ?? ''); if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || $d < $from) continue;
            if (DB::table('cal_non_working_days')->where('fk_id_country', $c)->where('d_day', $d)->exists()) { $have++; continue; }
            DB::table('cal_non_working_days')->insert(RecordService::fillNotNull('cal_non_working_days', ['fk_id_country' => $c, 'fk_id_ent' => 0, 'd_day' => $d, 'name' => mb_substr((string) ($e['title'] ?? 'Bank holiday'), 0, 100)])); $new++; }
        return ['ok' => true, 'division' => self::DIVISIONS[$division], 'new' => $new, 'kept' => $have, 'next' => DB::table('cal_non_working_days')->where('fk_id_country', $c)->where('d_day', '>=', date('Y-m-d'))->orderBy('d_day')->first(['d_day', 'name'])];
    }
}

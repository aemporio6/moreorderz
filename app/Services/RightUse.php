<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 26-12 17:35 (part 2): which single right a person really used – one line per person and right, touched once a day, written after the answer went out.
 * Only what a door asked for and allowed (Perm::need). A right no door has ever noted is "not known", never "not used".
 */
class RightUse
{
    public const DAYS = 30;
    private static array $seen = [];

    public static function note(?object $u, string $code): void { if ($u && ! Perm::viewing() && ! SecretLock::realOwner($u)) self::$seen[(int) $u->id][$code] = 1; }

    public static function write(): void
    {
        $s = self::$seen; self::$seen = []; if (! $s) return; $d = date('Y-m-d');
        try { if (! Cache::remember('right_use_ready', 600, fn () => Schema::hasTable('mo_right_use'))) return;
            foreach ($s as $id => $codes) foreach (array_keys($codes) as $c) if (strlen($c) <= 120 && Cache::add("ru:$id:$d:" . md5($c), 1, 90000))
                DB::statement('INSERT INTO mo_right_use (user_id, perm_code, first_on, last_on, days) VALUES (?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE days = days + (last_on <> VALUES(last_on)), last_on = VALUES(last_on)', [$id, $c, $d, $d]);
        } catch (\Throwable $e) { report($e); }
    }

    /** [last => code => day, known => codes somebody has used, since => first day of the record, ready] */
    public static function of(int $userId): array
    {
        $since = DB::table('mo_right_use')->min('first_on'); $since = $since ? substr((string) $since, 0, 10) : null;
        return ['last' => DB::table('mo_right_use')->where('user_id', $userId)->pluck('last_on', 'perm_code')->map(fn ($d) => substr((string) $d, 0, 10))->all(), 'known' => DB::table('mo_right_use')->distinct()->pluck('perm_code')->all(), 'since' => $since, 'ready' => $since && $since <= date('Y-m-d', strtotime('-' . self::DAYS . ' days'))];
    }
}

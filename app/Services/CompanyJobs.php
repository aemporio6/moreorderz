<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 26-12 17:35: another job in another company – "Manager in A, VA in B". Without a line here the main job counts everywhere, as before.
 * How: when the person works in such a company, the signed-in person simply IS that job for this request (only in memory, never saved), so every screen,
 * menu and door follows without knowing about it. What was taken from him by hand stays taken in every company; what was given to him by hand and his
 * extra jobs belong to the main job and do not come along. The real Owner has no such lines.
 */
class CompanyJobs
{
    private static array $of = [];
    private static ?bool $ready = null;
    public static function flush(): void { self::$of = []; self::$ready = null; }

    /** company => job code */
    public static function of(int $userId): array
    {
        if (! (self::$ready ??= Schema::hasTable('mo_user_company_jobs'))) return [];
        return self::$of[$userId] ??= DB::table('mo_user_company_jobs')->where('user_id', $userId)->orderBy('ent_id')->pluck('role_code', 'ent_id')->mapWithKeys(fn ($r, $e) => [(int) $e => (string) $r])->all();
    }

    /** The person of this request, in the company he works in now. */
    public static function apply(?object $u, ?int $ent): void
    {
        if (! $u instanceof User) return;
        if ($u->jobMain) { self::put($u, ...$u->jobMain); $u->jobMain = null; }      // the same person object again, maybe in another company
        if ($u->role_code === 'OWNER' || ! $ent) return;
        $job = self::of((int) $u->id)[$ent] ?? null; if (! $job || $job === 'OWNER') return;
        $r = Perm::roles()[$job] ?? null; if (! $r) return;
        $u->jobMain = [(string) $u->role_code, $u->custom_role]; self::put($u, (string) $r['like'], ! empty($r['system']) ? null : (string) $r['code']);
    }

    private static function put(User $u, string $base, ?string $custom): void
    {
        $u->setAttribute('role_code', $base); $u->setAttribute('custom_role', $custom); $u->syncOriginalAttributes(['role_code', 'custom_role']);      // not "changed": a save of this person never writes it
    }

    /** Is he working in another job than his main one right now? */
    public static function other(?object $u): bool { return $u instanceof User && $u->jobMain !== null; }

    public static function set(int $userId, array $jobs, int $by): void
    {
        $was = self::of($userId); $new = [];
        foreach ($jobs as $e => $j) { if (! $j) continue; if ($j === 'OWNER' || ! isset(Perm::roles()[$j])) throw new \InvalidArgumentException('Unknown job.'); if (! DB::table('t_enterprise')->where('id', (int) $e)->exists()) throw new \InvalidArgumentException('Unknown company.'); $new[(int) $e] = (string) $j; }
        ksort($new); if ($new === $was) return;
        DB::table('mo_user_company_jobs')->where('user_id', $userId)->delete();
        foreach ($new as $e => $j) DB::table('mo_user_company_jobs')->insert(['user_id' => $userId, 'ent_id' => $e, 'role_code' => $j, 'created_by' => $by, 'created_at' => now()]);
        Audit::log('mo_user_company_jobs', $userId, 'UPDATE', ['jobs' => [json_encode($was, JSON_FORCE_OBJECT), json_encode($new, JSON_FORCE_OBJECT)]], 'Another job in another company');
        self::flush();
    }
}

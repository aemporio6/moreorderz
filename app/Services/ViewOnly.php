<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 9.2 (owner 05-12 03:59 / 04:08): a "View only" person only looks. One switch on his access card; enforced at the door of every request
 * (SetContext for the signed-in app, DeviceAuth for the phone / Chrome door) – not screen by screen:
 *   - nothing that changes anything: every POST / PUT / PATCH / DELETE is refused, except his own sign-in matters below;
 *   - nothing taken out: exports, downloads, CSV / Excel files (GET) are refused too;
 *   - the sensitive zone does not exist for him (reveal, the secure code) – they are writes, so they are refused;
 *   - his rights to add / change / delete / approve / import / export read "no", so the screens show no such buttons.
 * Allowed: reading, Ask, search, dropdown lists, worked-out previews (nothing saved), his own screen preferences and saved views,
 * his own password, setting up his own two-step, the bell. The real Owner can never be made view only.
 */
class ViewOnly
{
    /** writes that only read or touch his own sign-in / screen */
    public const ALLOW = '#^api/(ask$|bell/read$|find/opened$|nav$|prefs/[^/]+$|views(/\d+/remove)?$|options/[^/]+/[^/]+$|form/[^/]+/calc$|products/view$|tasks/board/view$|sales/view-columns$'
        . '|me/(password|two-step|name)$|zone/close$|trusted-devices/\d+/end$|label-designs/preview$|po/\d+/landed/preview$|permissions/view-as$)#';
    /** reads that take data out */
    public const TAKE_OUT = '#(^|/)(export|exports|download|csv|xlsx|zip|chrome-extension|android-app)(/|$|\?)|\.csv$|/export/|/(csv|xlsx)$#';
    /** rights that are only looking */
    public const READ_CODE = '/(\.SEE$|\.VIEW$|:VIEW$|^report:|^menu:|\.MONEY$|^see_money$|\.forecast$|_may$)/';
    public const MESSAGE = 'View only: you can look at everything you are given, but nothing can be changed, imported or taken out. Ask the Owner if you need more.';

    public static function is(?object $u): bool
    {
        if (! $u || ! (int) ($u->view_only ?? 0)) return false;
        return ! ($u->role_code === 'OWNER' && ! $u->custom_role);
    }

    /** May this request go through for a view-only person? */
    public static function allowed(Request $r): bool
    {
        $path = ltrim($r->path(), '/');
        if ($r->isMethod('GET') || $r->isMethod('HEAD')) return ! preg_match(self::TAKE_OUT, $path);
        if ($r->isMethod('OPTIONS')) return true;
        return (bool) preg_match(self::ALLOW, $path);
    }

    public static function refuse(): \Illuminate\Http\JsonResponse { return response()->json(['message' => self::MESSAGE, 'view_only' => true], 403); }

    /** A right that only looks (shown and allowed); every other right reads "no" for him. */
    public static function readCode(string $code): bool { return (bool) preg_match(self::READ_CODE, $code); }

    public static function set(int $userId, bool $on, int $by): void
    {
        $u = DB::table('t_users')->where('id', $userId)->first() ?? throw new \InvalidArgumentException('Person not found.');
        if ($u->role_code === 'OWNER' && ! $u->custom_role) throw new \InvalidArgumentException('The Owner can never be made view only.');
        if ((bool) $u->view_only === $on) return;
        DB::table('t_users')->where('id', $userId)->update(['view_only' => $on ? 1 : 0]);
        Audit::log('t_users', $userId, 'UPDATE', ['view_only' => [(bool) $u->view_only, $on]], $on ? 'Access card: View only – looks, changes nothing' : 'Access card: View only switched off', (int) ($u->fk_id_ent ?? 0));
        Perm::flush();
    }
}

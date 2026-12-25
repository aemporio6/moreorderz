package com.moreorderz.capture;

import android.content.Context;
import android.content.SharedPreferences;
import android.view.Gravity;
import android.view.WindowManager;

/**
 * Owner 10-12 09:31: how the agent looks on HIS phone is his to set, inside the agent – the size of the round logo, how dull it goes when he is not
 * using it, hidden or shown, and where / how wide / how long / how large the asking bar is. One place holds every number; nothing is fixed in the code.
 */
final class Look {
    static final int SIZE = 54, IDLE = 35, POS = 2, WIDTH = 100, SECS = 12, TEXT = 15;      // the normal look
    private static SharedPreferences sp(Context c) { return c.getSharedPreferences("mo", 0); }
    private static int in(int v, int lo, int hi) { return Math.max(lo, Math.min(hi, v)); }

    static int size(Context c) { return in(sp(c).getInt("lk_size", SIZE), 32, 96); }             // dp
    static int idle(Context c) { return in(sp(c).getInt("lk_idle", IDLE), 10, 100); }            // % seen when not in use
    static boolean hidden(Context c) { return sp(c).getBoolean("lk_hide", false); }
    static int pos(Context c) { return in(sp(c).getInt("lk_bpos", POS), 0, 2); }                 // 0 top · 1 middle · 2 bottom
    static int width(Context c) { return in(sp(c).getInt("lk_bw", WIDTH), 55, 100); }            // % of the screen
    static int secs(Context c) { return in(sp(c).getInt("lk_bs", SECS), 4, 40); }
    static int text(Context c) { return in(sp(c).getInt("lk_bt", TEXT), 12, 22); }               // sp

    /** Owner 25-12 16:35: quiet is the normal way – the agent never asks, only a small sign lights up on the round logo. Off = the bar asks as before. */
    static boolean quiet(Context c) { return sp(c).getBoolean("quiet", true); }
    static void quiet(Context c, boolean on) { sp(c).edit().putBoolean("quiet", on).apply(); }
    /** Apps where it never looks (his own choice, from the logo's menu). */
    static boolean never(Context c, String pkg) { return (" " + sp(c).getString("never", "") + " ").contains(" " + pkg + " "); }
    static void never(Context c, String pkg, boolean on) { String s = (" " + sp(c).getString("never", "") + " ").replace(" " + pkg + " ", " ").trim(); sp(c).edit().putString("never", on ? (s + " " + pkg).trim() : s).apply(); }
    static String nevers(Context c) { return sp(c).getString("never", "").trim(); }
    static String app(Context c, String pkg) { try { return String.valueOf(c.getPackageManager().getApplicationLabel(c.getPackageManager().getApplicationInfo(pkg, 0))); } catch (Exception e) { return pkg; } }
    /** The one reminder of the day: from this hour on, only when papers wait. */
    static int hour(Context c) { return in(sp(c).getInt("rem_hour", 19), 0, 23); }

    static void set(Context c, String key, int v) { sp(c).edit().putInt(key, v).apply(); }
    static void hide(Context c, boolean on) { sp(c).edit().putBoolean("lk_hide", on).apply(); }
    static void normal(Context c) { sp(c).edit().remove("lk_size").remove("lk_idle").remove("lk_hide").remove("lk_bpos").remove("lk_bw").remove("lk_bs").remove("lk_bt").remove("bx").remove("by").apply(); }

    /** The asking bar goes where he put it, as wide as he made it. */
    static void place(Context c, WindowManager.LayoutParams p) {
        float d = c.getResources().getDisplayMetrics().density; int full = c.getResources().getDisplayMetrics().widthPixels - (int) (24 * d);
        p.width = full * width(c) / 100; p.x = 0; int at = pos(c);
        p.gravity = (at == 0 ? Gravity.TOP : at == 1 ? Gravity.CENTER_VERTICAL : Gravity.BOTTOM) | Gravity.CENTER_HORIZONTAL;
        p.y = at == 0 ? (int) (64 * d) : at == 1 ? 0 : (int) (100 * d);
    }
}

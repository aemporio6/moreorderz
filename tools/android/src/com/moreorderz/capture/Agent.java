package com.moreorderz.capture;

import android.app.Notification;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.database.ContentObserver;
import android.database.Cursor;
import android.graphics.Color;
import android.graphics.PixelFormat;
import android.graphics.drawable.GradientDrawable;
import android.net.Uri;
import android.os.Build;
import android.os.Handler;
import android.os.IBinder;
import android.os.Looper;
import android.provider.MediaStore;
import android.provider.Settings;
import android.view.Gravity;
import android.view.MotionEvent;
import android.view.View;
import android.view.WindowManager;
import android.widget.Button;
import android.widget.ImageView;
import android.widget.LinearLayout;
import android.widget.TextView;

/**
 * Owner 04-12 20:39: the MoreOrderz agent stays ON the phone's screen – a small round MO bubble over every app (drag it anywhere).
 * - A screenshot is taken → at once a card over the same screen: "Screenshot – send it to MoreOrderz?" → Send → the small MoreOrderz window
 *   (what it is, where it goes, Do it / Keep it) → back where he was.
 * - Words copied → tap the bubble → "Send the copied words?" in the same small window. (Android lets no app read what is copied in the background.)
 * - Words selected → MoreOrderz in the selection menu; a picture / file → Share → MoreOrderz – the same small window.
 * Needs once: "Display over other apps" and Photos (to notice a new screenshot). A notification says the agent is on.
 */
public class Agent extends Service {
    static Agent self;
    boolean hasBubble() { return bubble != null; }      // the small window hides the bubble while it is open
    /** One of our own windows is open: the logo stays away until the last of them is gone (they may overlap for a moment). */
    private static final java.util.Set<Integer> over = new java.util.HashSet<Integer>(); private static boolean covered() { return !over.isEmpty(); }
    static void cover(Object who, boolean on) { if (on) over.add(System.identityHashCode(who)); else over.remove(System.identityHashCode(who)); Agent a = self; if (a != null && a.bubble != null) { a.bubble.setVisibility(!covered() && !Look.hidden(a) ? View.VISIBLE : View.GONE); if (!covered()) a.awake(); } }
    private WindowManager wm; private View bubble; private View card; private ContentObserver shots; private long lastShot = -1;
    private final Handler h = new Handler(Looper.getMainLooper());

    static boolean canOverlay(Context c) { return Build.VERSION.SDK_INT < 23 || Settings.canDrawOverlays(c); }
    private int dp(int v) { return (int) (v * getResources().getDisplayMetrics().density + 0.5f); }
    private int overlayType() { return Build.VERSION.SDK_INT >= 26 ? 2038 /* TYPE_APPLICATION_OVERLAY */ : 2002 /* TYPE_PHONE */; }

    @Override public IBinder onBind(Intent i) { return null; }

    @Override public int onStartCommand(Intent i, int f, int id) {
        if (i != null && "stop".equals(i.getAction())) { stopSelf(); return START_NOT_STICKY; }
        if (i != null && "act".equals(i.getAction())) { press(i.getStringExtra("url"), i.getIntExtra("nid", 0)); return START_STICKY; }
        self = this; foreground(); Log.e(this, "agent_start", true, "overlay=" + canOverlay(this) + " quiet=" + Look.quiet(this) + " hidden=" + Look.hidden(this) + " mytool=" + MyTool.open(this) + " basket=" + Start.basket(this));
        if (bubble == null && canOverlay(this)) showBubble();
        if (shots == null) watchScreenshots();
        checkUpdate(); if (screen == null) watchScreen(); h.removeCallbacks(tick); h.postDelayed(tick, 1500);
        return START_STICKY;
    }

    // ---------- owner 24-12 18:17: what needs him shows ON TOP of any app, with its buttons – only that; the papers of WhatsApp Business wait quietly in one list ----------
    private android.content.BroadcastReceiver screen; private int waits = -1; private long every = 45000; private volatile boolean asking;
    private final Runnable tick = new Runnable() { public void run() { h.removeCallbacks(this); boolean awake = true; try { awake = ((android.os.PowerManager) getSystemService(POWER_SERVICE)).isInteractive(); } catch (Exception e) { }
        if (awake) { ask(); h.postDelayed(this, every); } } };      // screen off: nothing runs – the phone's own push takes over; screen on: asked at once
    private void watchScreen() { screen = new android.content.BroadcastReceiver() { @Override public void onReceive(Context c, Intent i) { h.removeCallbacks(tick); h.postDelayed(tick, 700); } }; try { registerReceiver(screen, new android.content.IntentFilter(Intent.ACTION_SCREEN_ON)); } catch (Exception e) { screen = null; } }

    private void ask() {
        if (asking) return; asking = true;
        new Thread(new Runnable() { public void run() {
            try { Out.run(Agent.this); MyTool.fresh(Agent.this); if (Papers.flush(Agent.this) > 0) h.post(new Runnable() { public void run() { foreground(); } }); final int w = Papers.scan(Agent.this); remind(w); if (w != waits) { waits = w; h.post(new Runnable() { public void run() { foreground(); badge(); } }); }
                if (Door.open(Agent.this)) { org.json.JSONObject j = new org.json.JSONObject(Door.get(Agent.this, "/api/device/now")); every = Math.max(20, j.optInt("every", 45)) * 1000L; org.json.JSONArray a = j.optJSONArray("items"); for (int k = 0; a != null && k < a.length(); k++) pop(a.getJSONObject(k)); }
            } catch (SecurityException e) { Door.set(Agent.this, "", ""); Log.e(Agent.this, "door", false, "key refused – connect again"); }
            catch (Exception e) { } finally { asking = false; }
        } }).start();
    }
    /** After the list was worked through. */
    /** A tool said no after the window was closed: one quiet line, and the number on the logo. */
    static void missed(Context c, final boolean fresh) { final Agent a = self; if (a == null) return; a.h.post(new Runnable() { public void run() { a.foreground(); a.badge(); int n = Out.bad(a); if (n == 0) try { ((NotificationManager) a.getSystemService(NOTIFICATION_SERVICE)).cancel(10); } catch (Exception e) { } if (n == 0 || !fresh || covered()) return;
        try { Notification.Builder nb = a.channel("mo_day", "Once a day: papers that wait", 2); nb.setContentTitle(n + (n == 1 ? " thing did not arrive" : " things did not arrive")).setContentText("Nothing is lost – tap to see why and try again.").setSmallIcon(R.mipmap.ic_launcher).setAutoCancel(true).setContentIntent(PendingIntent.getActivity(a, 4, new Intent(a, Basket.class).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK), 0x04000000)); ((NotificationManager) a.getSystemService(NOTIFICATION_SERVICE)).notify(10, nb.build()); } catch (Exception e) { } } }); }
    static void papers(Context c) { final Agent a = self; if (a == null) return; if (Out.bad(c) == 0) try { ((NotificationManager) a.getSystemService(NOTIFICATION_SERVICE)).cancel(10); } catch (Exception e) { } a.waits = Papers.waiting(c).size(); a.foreground(); a.badge(); }

    private Notification.Builder channel(String id, String name, int importance) throws Exception {
        if (Build.VERSION.SDK_INT < 26) return new Notification.Builder(this);
        Class<?> ch = Class.forName("android.app.NotificationChannel"); Object c = ch.getConstructor(String.class, CharSequence.class, int.class).newInstance(id, name, importance);
        if (importance >= 4) { ch.getMethod("enableVibration", boolean.class).invoke(c, true); ch.getMethod("setVibrationPattern", long[].class).invoke(c, new Object[] { new long[] { 0, 250, 120, 250 } }); }
        NotificationManager.class.getMethod("createNotificationChannel", ch).invoke(getSystemService(NOTIFICATION_SERVICE), c);
        return Notification.Builder.class.getConstructor(Context.class, String.class).newInstance(this, id);
    }

    /** One message: a pop-up on top (importance high), sound, up to two buttons that answer without opening the tool. */
    private void pop(org.json.JSONObject m) {
        try { int nid = 1000 + (int) (m.optLong("id") % 1000000); Notification.Builder nb = channel("mo_now", "Needs you now", 4); String text = m.optString("text");
            nb.setContentTitle("MoreOrderz · " + m.optString("title")).setContentText(text).setStyle(new Notification.BigTextStyle().bigText(text)).setSmallIcon(R.mipmap.ic_launcher).setAutoCancel(true).setWhen(System.currentTimeMillis());
            if (Build.VERSION.SDK_INT < 26) nb.setPriority(Notification.PRIORITY_HIGH).setDefaults(Notification.DEFAULT_ALL);
            Intent open = new Intent(Intent.ACTION_VIEW, Uri.parse(m.optString("url"))).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK); nb.setContentIntent(PendingIntent.getActivity(this, nid, open, 0x04000000 | 0x08000000));
            org.json.JSONArray a = m.optJSONArray("actions");
            for (int k = 0; a != null && k < a.length() && k < 2; k++) { Intent s = new Intent(this, Agent.class).setAction("act").setData(Uri.parse("mo://" + nid + "/" + k)).putExtra("url", a.getJSONObject(k).optString("url")).putExtra("nid", nid);
                nb.addAction(new Notification.Action.Builder(0, a.getJSONObject(k).optString("title"), PendingIntent.getService(this, nid * 2 + k, s, 0x04000000 | 0x08000000)).build()); }
            ((NotificationManager) getSystemService(NOTIFICATION_SERVICE)).notify(nid, nb.build()); Log.e(this, "pop", true, m.optString("title"));
        } catch (Exception e) { Log.e(this, "pop", false, String.valueOf(e)); }
    }
    private void press(final String url, final int nid) {
        new Thread(new Runnable() { public void run() { String s; try { s = new org.json.JSONObject(Door.press(Agent.this, String.valueOf(url))).optString("message", "Done"); } catch (Exception e) { s = "It did not go – open MoreOrderz."; Log.e(Agent.this, "press", false, String.valueOf(e.getMessage())); }
            final String t = s; h.post(new Runnable() { public void run() { ((NotificationManager) getSystemService(NOTIFICATION_SERVICE)).cancel(nid); android.widget.Toast.makeText(Agent.this, "MoreOrderz: " + t, android.widget.Toast.LENGTH_LONG).show(); } }); } }).start();
    }

    /** Owner 25-12 15:48: one line a day (19:00, his to change), only when something waits; no sound. */
    private void remind(int w) {
        java.util.Calendar k = java.util.Calendar.getInstance(); if (k.get(java.util.Calendar.HOUR_OF_DAY) < Look.hour(this)) return; android.content.SharedPreferences sp = getSharedPreferences("mo", 0);
        String day = k.get(java.util.Calendar.YEAR) + "-" + k.get(java.util.Calendar.DAY_OF_YEAR); if (day.equals(sp.getString("rem_day", ""))) return; sp.edit().putString("rem_day", day).apply(); final int b = Tray.size(this); if (w + b <= 0) return;
        try { Notification.Builder nb = channel("mo_day", "Once a day: papers that wait", 2); Intent o = new Intent(this, Basket.class).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            nb.setContentTitle(b > 0 ? b + (b == 1 ? " thing waits" : " things wait") + " in the basket" : w + (w == 1 ? " new file" : " new files") + " on this phone").setContentText(b > 0 && w > 0 ? "And " + w + (w == 1 ? " new file" : " new files") + " on this phone. Tap to send." : "Tap to look, take or send.").setSmallIcon(R.mipmap.ic_launcher).setAutoCancel(true).setContentIntent(PendingIntent.getActivity(this, 3, o, 0x04000000));
            ((NotificationManager) getSystemService(NOTIFICATION_SERVICE)).notify(9, nb.build()); Log.e(this, "remind", true, String.valueOf(w)); } catch (Exception e) { Log.e(this, "remind", false, String.valueOf(e)); }
    }

    // ---------- owner 25-12 16:35: quiet – nothing asks; a small sign on the logo says "I have it", one tap on the logo puts it first in the menu ----------
    /* owner 26-12 02:20: he took words and a screenshot – the second had wiped out the first. Every thing stays in the menu for two minutes; a "live" one only while that app still holds it. */
    static final class Got { String text, app; Runnable go, take; boolean live; long at; } private static final int KEEP = 120000, DAY = 86400000, LIT = 10000;
    private final java.util.LinkedList<Got> gots = new java.util.LinkedList<Got>(); private TextView tip; private boolean lit;
    private final Runnable dim = new Runnable() { public void run() { unlit(); } };
    static void hint(final String sign, final String label, final String pkg, boolean live, final Runnable go, final Runnable take) { final Agent a = self; if (a == null || a.bubble == null || a.tip == null) return;
        Got g = new Got(); g.text = sign + "  " + label; g.app = pkg; g.go = go; g.take = take; g.live = live; g.at = System.currentTimeMillis();
        for (java.util.Iterator<Got> i = a.gots.iterator(); i.hasNext(); ) { Got o = i.next(); if (o.text.equals(g.text) || (o.live && live) || ("📝".equals(sign) && o.text.startsWith("📝") && g.at - o.at < 6000)) i.remove(); }      // the selection grows under his finger: one line, not five
        a.gots.addFirst(g); while (a.gots.size() > 20) a.gots.removeLast();
        a.lit = true; a.tip.setText(sign); a.tip.setVisibility(View.VISIBLE); if (!covered()) a.bubble.setVisibility(View.VISIBLE);      // "it comes out again and again": only the small sign, a few seconds – the logo stays as dull as he set it
        android.util.Log.i("MOAgent", "hint " + sign); a.h.removeCallbacks(a.dim); a.h.postDelayed(a.dim, LIT); }
    private void unlit() { h.removeCallbacks(dim); if (!lit) return; lit = false; if (tip != null) tip.setVisibility(View.GONE); if (bubble != null && (Look.hidden(this) || covered())) bubble.setVisibility(View.GONE); }
    private java.util.List<Got> fresh() { java.util.List<Got> l = new java.util.ArrayList<Got>(); for (java.util.Iterator<Got> i = gots.iterator(); i.hasNext(); ) { Got g = i.next(); long old = System.currentTimeMillis() - g.at; if (old > (g.live ? KEEP : DAY)) i.remove(); else if (old <= KEEP) l.add(g); } return l; }
    /** What he had in his hand today and did not take – only in memory, only what can still be taken. */
    static java.util.List<Got> seen() { java.util.List<Got> l = new java.util.ArrayList<Got>(); if (self != null) { self.fresh(); for (Got g : self.gots) if (!g.live) l.add(g); } return l; }
    static void take(Got g) { if (self != null) self.gots.remove(g); g.take.run(); }
    /** One tap while the sign stands on the logo: that thing goes into the basket, nothing opens. No sign: the basket opens. */
    private void tap() { java.util.List<Got> f = fresh(); if (lit && !f.isEmpty()) { unlit(); take(f.get(0)); return; } unlit(); Log.e(this, "basket_open", true, ""); startActivity(new Intent(this, Basket.class).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP)); }
    /** The other app's Copy menu went away. A screenshot alone does that, so the line stays its two minutes; if it can really not be taken any more, the press says so. */
    static void unhint() { Agent a = self; if (a != null) a.unlit(); }
    /** "Where to" pressed in the menu before the thing itself: it holds for the next window only. */
    private static int want; private static long wantAt; static int want() { int w = System.currentTimeMillis() - wantAt < 180000 ? want : 0; want = 0; return w; } static void want(int d) { want = d; wantAt = System.currentTimeMillis(); }

    /** The number of waiting papers on the round logo. */
    private TextView dot;
    private void badge() { if (dot == null) return; int n = Tray.size(this) + Out.bad(this); dot.setText(n > 9 ? "9+" : String.valueOf(n)); dot.setVisibility(n > 0 ? View.VISIBLE : View.GONE); }

    private void foreground() {
        try {
            Notification.Builder nb;
            if (Build.VERSION.SDK_INT >= 26) {      // a channel (Android 8+) – made by name so the app builds against the old platform
                Class<?> ch = Class.forName("android.app.NotificationChannel");
                Object c = ch.getConstructor(String.class, CharSequence.class, int.class).newInstance("mo_agent", "MoreOrderz agent", 2);
                NotificationManager nm = (NotificationManager) getSystemService(NOTIFICATION_SERVICE);
                NotificationManager.class.getMethod("createNotificationChannel", ch).invoke(nm, c);
                nb = Notification.Builder.class.getConstructor(Context.class, String.class).newInstance(this, "mo_agent");
            } else nb = new Notification.Builder(this);
            final int b = Tray.size(this); Intent open = new Intent(this, Basket.class).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);      // one quiet line, never a second notification: the papers stand in it
            nb.setContentTitle(b > 0 ? "Basket: " + b + (b == 1 ? " thing" : " things") : "MoreOrderz agent is on").setContentText(waits > 0 ? waits + (waits == 1 ? " new file" : " new files") + " on this phone – nothing goes until you press Send." : b > 0 ? "Nothing goes until you press Send." : "Select something, then tap the round logo.")
              .setSmallIcon(R.mipmap.ic_launcher).setOngoing(true).setContentIntent(PendingIntent.getActivity(this, 2, open, 0x04000000 /* IMMUTABLE */));
            startForeground(7, nb.build());
        } catch (Exception e) { /* the bubble still works while the app runs */ }
    }

    /** Owner 04-12 23:48: no hunting for downloads – the agent itself says when a newer app is on the server (once in 12 hours), one tap updates. */
    private void checkUpdate() {
        final android.content.SharedPreferences sp = getSharedPreferences("mo", 0); if (System.currentTimeMillis() - sp.getLong("upd", 0) < 12 * 3600 * 1000L) return;
        sp.edit().putLong("upd", System.currentTimeMillis()).apply();
        new Thread(new Runnable() { public void run() {
            try { final String base = getString(R.string.base_url); java.net.HttpURLConnection c = (java.net.HttpURLConnection) new java.net.URL(base + "/android-version").openConnection(); c.setConnectTimeout(8000); c.setReadTimeout(8000);
                java.util.Scanner sc = new java.util.Scanner(c.getInputStream()).useDelimiter("\\A"); String body = sc.hasNext() ? sc.next() : ""; sc.close();
                java.util.regex.Matcher m = java.util.regex.Pattern.compile("\"code\"\\s*:\\s*(\\d+).*?\"name\"\\s*:\\s*\"([^\"]*)\"", java.util.regex.Pattern.DOTALL).matcher(body);
                int mine = getPackageManager().getPackageInfo(getPackageName(), 0).versionCode;
                if (m.find() && Integer.parseInt(m.group(1)) > mine) { final String name = m.group(2);
                    Notification.Builder nb = Build.VERSION.SDK_INT >= 26 ? Notification.Builder.class.getConstructor(Context.class, String.class).newInstance(Agent.this, "mo_agent") : new Notification.Builder(Agent.this);
                    Intent dl = new Intent(Intent.ACTION_VIEW, Uri.parse(base + "/api/devices/android-app?v=" + name)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
                    nb.setContentTitle("MoreOrderz agent " + name + " is ready").setContentText("Tap to update – open the file, then Update.").setSmallIcon(R.mipmap.ic_launcher).setAutoCancel(true)
                      .setContentIntent(PendingIntent.getActivity(Agent.this, 1, dl, 0x04000000));
                    ((NotificationManager) getSystemService(NOTIFICATION_SERVICE)).notify(8, nb.build()); }
            } catch (Exception e) { }
        } }).start();
    }

    private WindowManager.LayoutParams lp(int w, int hgt) {
        WindowManager.LayoutParams p = new WindowManager.LayoutParams(w, hgt, overlayType(), WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE | WindowManager.LayoutParams.FLAG_LAYOUT_NO_LIMITS, PixelFormat.TRANSLUCENT);
        p.gravity = Gravity.TOP | Gravity.START; return p;
    }

    /** Owner 10-12 09:31: the round MoreOrderz seal instead of the letters MO – his size, dull when he is not using it, hidden if he wants. */
    private WindowManager.LayoutParams bp; private final Runnable dull = new Runnable() { public void run() { if (bubble != null) bubble.animate().alpha(Look.idle(Agent.this) / 100f).setDuration(600).start(); } };
    private void awake() { if (bubble == null) return; h.removeCallbacks(dull); bubble.animate().cancel(); bubble.setAlpha(1f); h.postDelayed(dull, 4000); }
    static void applyLook() { Agent a = self; if (a == null || a.bubble == null || a.bp == null) return;
        a.bp.width = a.bp.height = a.dp(Look.size(a)); try { a.wm.updateViewLayout(a.bubble, a.bp); } catch (Exception x) { }
        a.bubble.setVisibility(Look.hidden(a) ? View.GONE : View.VISIBLE); a.awake(); }

    private void showBubble() {
        wm = (WindowManager) getSystemService(WINDOW_SERVICE);
        ImageView im = new ImageView(this); im.setImageResource(R.drawable.mo_seal); im.setScaleType(ImageView.ScaleType.FIT_CENTER);
        android.widget.FrameLayout b = new android.widget.FrameLayout(this); b.setContentDescription("MoreOrderz"); b.addView(im, new android.widget.FrameLayout.LayoutParams(-1, -1));
        dot = new TextView(this); dot.setTextSize(11); dot.setTextColor(Color.WHITE); dot.setGravity(Gravity.CENTER); dot.getPaint().setFakeBoldText(true); GradientDrawable dg = new GradientDrawable(); dg.setShape(GradientDrawable.OVAL); dg.setColor(Color.parseColor("#B42318")); dot.setBackground(dg);
        b.addView(dot, new android.widget.FrameLayout.LayoutParams(dp(18), dp(18), Gravity.TOP | Gravity.END)); badge();
        tip = new TextView(this); tip.setTextSize(13); tip.setGravity(Gravity.CENTER); GradientDrawable tg = new GradientDrawable(); tg.setShape(GradientDrawable.OVAL); tg.setColor(Color.WHITE); tg.setStroke(dp(2), Color.parseColor("#1F7A4D")); tip.setBackground(tg); tip.setVisibility(View.GONE);
        b.addView(tip, new android.widget.FrameLayout.LayoutParams(dp(26), dp(26), Gravity.BOTTOM | Gravity.START));
        final WindowManager.LayoutParams p = lp(dp(Look.size(this)), dp(Look.size(this))); p.x = getSharedPreferences("mo", 0).getInt("bx", dp(8)); p.y = getSharedPreferences("mo", 0).getInt("by", dp(220)); bp = p;
        b.setOnTouchListener(new View.OnTouchListener() {
            int sx, sy; float tx, ty; boolean moved, held; final Runnable hold = new Runnable() { public void run() { held = true; try { ((android.os.Vibrator) getSystemService(VIBRATOR_SERVICE)).vibrate(25); } catch (Exception e) { } showMenu(); } };
            public boolean onTouch(View v, MotionEvent e) {
                switch (e.getAction()) {
                    case MotionEvent.ACTION_DOWN: sx = p.x; sy = p.y; tx = e.getRawX(); ty = e.getRawY(); moved = held = false; h.postDelayed(hold, 600); h.removeCallbacks(dull); v.animate().cancel(); v.setAlpha(1f); return true;
                    case MotionEvent.ACTION_MOVE: int dx = (int) (e.getRawX() - tx), dy = (int) (e.getRawY() - ty); if (Math.abs(dx) > dp(6) || Math.abs(dy) > dp(6)) { moved = true; h.removeCallbacks(hold); }
                        if (moved) { p.x = sx + dx; p.y = sy + dy; try { wm.updateViewLayout(bubble, p); } catch (Exception x) { } } return true;
                    case MotionEvent.ACTION_UP: case MotionEvent.ACTION_CANCEL: h.postDelayed(dull, 4000);
                        if (e.getAction() == MotionEvent.ACTION_CANCEL) { h.removeCallbacks(hold); return true; }
                        h.removeCallbacks(hold); if (held) return true; if (!moved) tap(); else getSharedPreferences("mo", 0).edit().putInt("bx", p.x).putInt("by", p.y).apply(); return true;
                }
                return false;
            }
        });
        bubble = b; try { wm.addView(b, p); Log.e(this, "bubble", true, "shown"); } catch (Exception e) { bubble = null; Log.e(this, "bubble", false, String.valueOf(e)); }
        if (bubble != null) { if (Look.hidden(this) || covered()) bubble.setVisibility(View.GONE); awake(); }
    }

    /** One bar exactly as he set it – so he sees the change while he moves the sliders. */
    static void sampleBar() { Agent a = self; if (a != null) a.showShotCard(null, "This is how the bar looks"); }

    /** Owner 05-12 03:18: tap MO → a small menu right there – 📸 This screen · 📋 What I copied · 🖼 Last picture – nothing depends on another app's buttons. */
    private void showMenu() {
        Log.e(this, "menu_open", true, fresh().size() + " things"); unlit(); menu(0); }
    private static String signs(java.util.List<Got> l) { StringBuilder b = new StringBuilder(); for (Got g : l) b.append(g.text.split(" ")[0]).append(' '); return b.toString(); }
    private void menu(final int to) {
        if (wm == null) wm = (WindowManager) getSystemService(WINDOW_SERVICE); removeCard();
        LinearLayout box = new LinearLayout(this); box.setOrientation(LinearLayout.VERTICAL); box.setPadding(dp(12), dp(12), dp(12), dp(12));
        GradientDrawable g = new GradientDrawable(); g.setCornerRadius(dp(18)); g.setColor(Color.WHITE); g.setStroke(dp(2), Color.parseColor("#0F766E")); box.setBackground(g); final boolean two = MyTool.open(this);
        TextView t = new TextView(this); t.setText(two ? "Where to? Press now, or choose later" : "MoreOrderz – send to the tool"); t.setTextColor(Color.parseColor("#0F766E")); t.setTextSize(15); t.getPaint().setFakeBoldText(true); t.setPadding(dp(4), 0, 0, 0); box.addView(t);
        if (two) SendTo.three(box, to, 0, true, new SendTo.Pick() { public void pick(int d) { menu(d == to ? 0 : d); } });
        final java.util.List<Got> got = fresh(); android.util.Log.i("MOAgent", "menu things " + signs(got)); java.util.List<String[]> items = new java.util.ArrayList<String[]>(); String app = null; for (int k = 0; k < got.size() && k < 3; k++) { items.add(new String[] { got.get(k).text, "got" + k }); if (app == null) app = got.get(k).app; } final String ha = app;
        for (String[] q : new String[][] { { "📸  This screen", "shot" }, { "📁  Choose a file", "file" }, { "📋  What I copied", "clip" }, { "🖼  Last picture / screenshot", "last" }, { "🧺  Basket" + (Tray.size(this) > 0 ? " (" + Tray.size(this) + ")" : "") + " ·" + " new files and what I sent", "papers" }, { "⚙  Settings", "set" } }) items.add(q);
        if (ha != null) items.add(new String[] { "🔕  Never in " + Look.app(this, ha), "never" }); items.add(new String[] { "✕  Close", "x" });
        for (final String[] it : items) { Button bt = new Button(this); bt.setText(it[0]); bt.setAllCaps(false); bt.setTextSize(16); bt.setGravity(Gravity.START | Gravity.CENTER_VERTICAL); final boolean mine = it[1].startsWith("got");
            if (!got.isEmpty()) { bt.setSingleLine(true); bt.setEllipsize(android.text.TextUtils.TruncateAt.MIDDLE); }
            if (mine) { bt.setTextColor(Color.WHITE); bt.setBackgroundColor(Color.parseColor("#0F766E")); }
            bt.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { removeCard(); Log.e(Agent.this, "menu_pick", true, it[1] + (to > 0 ? " to " + Out.to(to) : "")); want(to);
                if (mine) { Got o = got.get(it[1].charAt(3) - '0'); gots.remove(o); o.go.run(); }
                else if ("never".equals(it[1])) { Look.never(Agent.this, ha, true); android.widget.Toast.makeText(Agent.this, "MoreOrderz does not look in " + Look.app(Agent.this, ha) + " any more. Settings brings it back.", android.widget.Toast.LENGTH_LONG).show(); }
                else if ("shot".equals(it[1])) startActivity(new Intent(Agent.this, Shot.class).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK));
                else if ("file".equals(it[1])) startActivity(new Intent(Agent.this, Go.class).setAction(Go.PICK).setType("*/*").putExtra("many", true).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP));
                else if ("clip".equals(it[1])) openWindow(Go.BUBBLE, null);
                else if ("last".equals(it[1])) startActivity(new Intent(Agent.this, SendTo.class).setAction(Go.LAST).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP));
                else if ("papers".equals(it[1])) startActivity(new Intent(Agent.this, Basket.class).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP));
                else if ("set".equals(it[1])) startActivity(new Intent(Agent.this, Start.class).putExtra("look", true).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP)); } });
            LinearLayout.LayoutParams lpb = new LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, dp(48)); lpb.topMargin = dp(5); box.addView(bt, lpb); }
        android.widget.ScrollView sc = new android.widget.ScrollView(this); sc.addView(box);      // a small phone, or lying on its side
        WindowManager.LayoutParams p = lp(Math.min(getResources().getDisplayMetrics().widthPixels - dp(40), dp(340)), WindowManager.LayoutParams.WRAP_CONTENT); p.flags &= ~WindowManager.LayoutParams.FLAG_LAYOUT_NO_LIMITS;
        p.gravity = Gravity.CENTER; card = sc; final View mine = sc; try { wm.addView(sc, p); } catch (Exception e) { card = null; }
        h.postDelayed(new Runnable() { public void run() { if (card == mine) removeCard(); } }, 20000);
    }

    private void openWindow(String action, Uri data) {
        Intent g = new Intent(this, SendTo.class).setAction(action).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        if (data != null) g.setData(data).addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
        startActivity(g);
    }

    /** A new picture in Screenshots → a card over the same screen. */
    private void watchScreenshots() {
        shots = new ContentObserver(h) { @Override public void onChange(boolean self) { h.postDelayed(new Runnable() { public void run() { checkShot(); } }, 900); } };
        try { getContentResolver().registerContentObserver(MediaStore.Images.Media.EXTERNAL_CONTENT_URI, true, shots); } catch (Exception e) { shots = null; }
    }

    private void checkShot() {
        Cursor c = null;
        try {
            c = getContentResolver().query(MediaStore.Images.Media.EXTERNAL_CONTENT_URI, new String[] { "_id", "_data", "date_added", "_display_name" }, null, null, "date_added DESC");
            if (c == null || !c.moveToFirst()) return;
            long id = c.getLong(0); String path = String.valueOf(c.getString(1)) + " " + String.valueOf(c.getString(3)); long added = c.getLong(2);
            if (id == lastShot || System.currentTimeMillis() / 1000 - added > 20) return;      // owner 21:28: every new picture – a screenshot, a photo, one saved from WhatsApp or a page
            String where = path.toLowerCase(); boolean shotPic = where.contains("screenshot");
            if (!shotPic && (where.contains("whatsapp") || where.contains("telegram") || where.contains("/android/media/") || where.contains("/.")) ) { lastShot = id; return; }      // owner 24-12: pictures that only arrived in a chat never ask – he was asked for every one of them
            lastShot = id; Log.e(this, "new_picture", true, path.toLowerCase().contains("screenshot") ? "screenshot" : "picture"); final Uri pic = Uri.withAppendedPath(MediaStore.Images.Media.EXTERNAL_CONTENT_URI, String.valueOf(id));
            if (Look.quiet(this)) { hint("🖼", (shotPic ? "Screenshot" : "New picture") + " of " + new java.text.SimpleDateFormat("HH:mm:ss", java.util.Locale.ENGLISH).format(new java.util.Date()), null, false, new Runnable() { public void run() { openWindow(Go.SHOT, pic); } }, new Runnable() { public void run() { Tray.take(Agent.this, pic, null, null, shotPic ? "Screenshot" : "Pictures", "", null); } }); return; }
            showShotCard(pic, path.toLowerCase().contains("screenshot") ? "Screenshot" : "New picture");
        } catch (Exception e) { Log.e(this, "new_picture", false, String.valueOf(e)); } finally { if (c != null) c.close(); }
    }

    private void showShotCard(final Uri shot, String what) {
        if (!canOverlay(this)) return; if (wm == null) wm = (WindowManager) getSystemService(WINDOW_SERVICE); removeCard();
        LinearLayout box = new LinearLayout(this); box.setOrientation(LinearLayout.HORIZONTAL); box.setGravity(Gravity.CENTER_VERTICAL); box.setPadding(dp(14), dp(10), dp(10), dp(10));
        GradientDrawable g = new GradientDrawable(); g.setCornerRadius(dp(16)); g.setColor(Color.WHITE); g.setStroke(dp(2), Color.parseColor("#0F766E")); box.setBackground(g);
        TextView t = new TextView(this); t.setText(shot == null ? what : what + " – send it to MoreOrderz?"); t.setTextColor(Color.parseColor("#1F2933")); t.setTextSize(Look.text(this));
        box.addView(t, new LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.WRAP_CONTENT, 1));
        Button no = new Button(this); no.setText("No"); no.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { removeCard(); } });
        Button yes = new Button(this); yes.setText("Send"); yes.setTextColor(Color.WHITE); yes.setBackgroundColor(Color.parseColor("#0F766E"));
        yes.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { removeCard(); if (shot != null) openWindow(Go.SHOT, shot); } });
        box.addView(no); box.addView(yes);
        WindowManager.LayoutParams p = lp(WindowManager.LayoutParams.MATCH_PARENT, WindowManager.LayoutParams.WRAP_CONTENT); Look.place(this, p);
        final View mine = box; card = box; try { wm.addView(box, p); } catch (Exception e) { card = null; }
        h.postDelayed(new Runnable() { public void run() { if (card == mine) removeCard(); } }, Look.secs(this) * 1000L);
    }

    private void removeCard() { if (card != null) { try { wm.removeView(card); } catch (Exception e) { } card = null; } }

    @Override public void onDestroy() {
        self = null; h.removeCallbacks(tick); if (screen != null) { try { unregisterReceiver(screen); } catch (Exception e) { } screen = null; } dot = null; removeCard(); if (bubble != null) { try { wm.removeView(bubble); } catch (Exception e) { } bubble = null; }
        if (shots != null) { getContentResolver().unregisterContentObserver(shots); shots = null; }
        super.onDestroy();
    }
}

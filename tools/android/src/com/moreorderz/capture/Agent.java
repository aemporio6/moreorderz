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
    static void bubbleVisible(boolean on) { Agent a = self; if (a != null && a.bubble != null) { a.bubble.setVisibility(on && !Look.hidden(a) ? View.VISIBLE : View.GONE); if (on) a.awake(); } }
    private WindowManager wm; private View bubble; private View card; private ContentObserver shots; private long lastShot = -1;
    private final Handler h = new Handler(Looper.getMainLooper());

    static boolean canOverlay(Context c) { return Build.VERSION.SDK_INT < 23 || Settings.canDrawOverlays(c); }
    private int dp(int v) { return (int) (v * getResources().getDisplayMetrics().density + 0.5f); }
    private int overlayType() { return Build.VERSION.SDK_INT >= 26 ? 2038 /* TYPE_APPLICATION_OVERLAY */ : 2002 /* TYPE_PHONE */; }

    @Override public IBinder onBind(Intent i) { return null; }

    @Override public int onStartCommand(Intent i, int f, int id) {
        if (i != null && "stop".equals(i.getAction())) { stopSelf(); return START_NOT_STICKY; }
        self = this; foreground(); Log.e(this, "agent_start", true, "overlay=" + canOverlay(this));
        if (bubble == null && canOverlay(this)) showBubble();
        if (shots == null) watchScreenshots();
        checkUpdate();
        return START_STICKY;
    }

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
            Intent open = new Intent(this, Start.class).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            nb.setContentTitle("MoreOrderz agent is on").setContentText("Screenshots and copied words can go to MoreOrderz – tap the round MoreOrderz logo.")
              .setSmallIcon(R.mipmap.ic_launcher).setOngoing(true).setContentIntent(PendingIntent.getActivity(this, 0, open, 0x04000000 /* IMMUTABLE */));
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
        ImageView b = new ImageView(this); b.setImageResource(R.drawable.mo_seal); b.setScaleType(ImageView.ScaleType.FIT_CENTER); b.setContentDescription("MoreOrderz");
        final WindowManager.LayoutParams p = lp(dp(Look.size(this)), dp(Look.size(this))); p.x = getSharedPreferences("mo", 0).getInt("bx", dp(8)); p.y = getSharedPreferences("mo", 0).getInt("by", dp(220)); bp = p;
        b.setOnTouchListener(new View.OnTouchListener() {
            int sx, sy; float tx, ty; boolean moved;
            public boolean onTouch(View v, MotionEvent e) {
                switch (e.getAction()) {
                    case MotionEvent.ACTION_DOWN: sx = p.x; sy = p.y; tx = e.getRawX(); ty = e.getRawY(); moved = false; h.removeCallbacks(dull); v.animate().cancel(); v.setAlpha(1f); return true;
                    case MotionEvent.ACTION_MOVE: int dx = (int) (e.getRawX() - tx), dy = (int) (e.getRawY() - ty); if (Math.abs(dx) > dp(6) || Math.abs(dy) > dp(6)) moved = true;
                        if (moved) { p.x = sx + dx; p.y = sy + dy; try { wm.updateViewLayout(bubble, p); } catch (Exception x) { } } return true;
                    case MotionEvent.ACTION_UP: case MotionEvent.ACTION_CANCEL: h.postDelayed(dull, 4000);
                        if (e.getAction() == MotionEvent.ACTION_CANCEL) return true;
                        if (!moved) showMenu(); else getSharedPreferences("mo", 0).edit().putInt("bx", p.x).putInt("by", p.y).apply(); return true;
                }
                return false;
            }
        });
        bubble = b; try { wm.addView(b, p); Log.e(this, "bubble", true, "shown"); } catch (Exception e) { bubble = null; Log.e(this, "bubble", false, String.valueOf(e)); }
        if (bubble != null) { if (Look.hidden(this)) bubble.setVisibility(View.GONE); awake(); }
    }

    /** One bar exactly as he set it – so he sees the change while he moves the sliders. */
    static void sampleBar() { Agent a = self; if (a != null) a.showShotCard(null, "This is how the bar looks"); }

    /** Owner 05-12 03:18: tap MO → a small menu right there – 📸 This screen · 📋 What I copied · 🖼 Last picture – nothing depends on another app's buttons. */
    private void showMenu() {
        Log.e(this, "menu_open", true, "");
        if (wm == null) wm = (WindowManager) getSystemService(WINDOW_SERVICE); removeCard();
        LinearLayout box = new LinearLayout(this); box.setOrientation(LinearLayout.VERTICAL); box.setPadding(dp(12), dp(12), dp(12), dp(12));
        GradientDrawable g = new GradientDrawable(); g.setCornerRadius(dp(18)); g.setColor(Color.WHITE); g.setStroke(dp(2), Color.parseColor("#0F766E")); box.setBackground(g);
        TextView t = new TextView(this); t.setText("MoreOrderz – send to the tool"); t.setTextColor(Color.parseColor("#0F766E")); t.setTextSize(15); t.getPaint().setFakeBoldText(true); t.setPadding(dp(4), 0, 0, dp(6)); box.addView(t);
        String[][] items = { { "📸  This screen", "shot" }, { "📋  What I copied", "clip" }, { "🖼  Last picture / screenshot", "last" }, { "⚙  Settings – size · dull · hide · bar", "set" }, { "✕  Close", "x" } };
        for (final String[] it : items) { Button bt = new Button(this); bt.setText(it[0]); bt.setAllCaps(false); bt.setTextSize(16); bt.setGravity(Gravity.START | Gravity.CENTER_VERTICAL);
            if ("shot".equals(it[1])) { bt.setTextColor(Color.WHITE); bt.setBackgroundColor(Color.parseColor("#0F766E")); }
            bt.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { removeCard(); Log.e(Agent.this, "menu_pick", true, it[1]);
                if ("shot".equals(it[1])) startActivity(new Intent(Agent.this, Shot.class).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK));
                else if ("clip".equals(it[1])) openWindow(Go.BUBBLE, null);
                else if ("last".equals(it[1])) startActivity(new Intent(Agent.this, Go.class).setAction(Go.LAST).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK));
                else if ("set".equals(it[1])) startActivity(new Intent(Agent.this, Start.class).putExtra("look", true).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP)); } });
            LinearLayout.LayoutParams lpb = new LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, dp(52)); lpb.topMargin = dp(6); box.addView(bt, lpb); }
        WindowManager.LayoutParams p = lp(Math.min(getResources().getDisplayMetrics().widthPixels - dp(40), dp(330)), WindowManager.LayoutParams.WRAP_CONTENT);
        p.gravity = Gravity.CENTER; card = box; try { wm.addView(box, p); } catch (Exception e) { card = null; }
        h.postDelayed(new Runnable() { public void run() { removeCard(); } }, 15000);
    }

    private void openWindow(String action, Uri data) {
        Intent g = new Intent(this, Go.class).setAction(action).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);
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
            lastShot = id; Log.e(this, "new_picture", true, path.toLowerCase().contains("screenshot") ? "screenshot" : "picture"); showShotCard(Uri.withAppendedPath(MediaStore.Images.Media.EXTERNAL_CONTENT_URI, String.valueOf(id)), path.toLowerCase().contains("screenshot") ? "Screenshot" : "New picture");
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
        self = null; removeCard(); if (bubble != null) { try { wm.removeView(bubble); } catch (Exception e) { } bubble = null; }
        if (shots != null) { getContentResolver().unregisterContentObserver(shots); shots = null; }
        super.onDestroy();
    }
}

package com.moreorderz.capture;

import android.accessibilityservice.AccessibilityService;
import android.content.Intent;
import android.graphics.Color;
import android.graphics.PixelFormat;
import android.graphics.drawable.GradientDrawable;
import android.os.Handler;
import android.os.Looper;
import android.view.Gravity;
import android.view.View;
import android.view.WindowManager;
import android.view.accessibility.AccessibilityEvent;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.TextView;
import java.util.List;

/**
 * Owner 04-12 21:13: "I select anything – the agent comes at once and asks". Android tells this helper (Accessibility) when words are selected
 * in any app; a card shows over the same screen: "Send '…' to MoreOrderz?" Send → the small MoreOrderz window with the words, read at once.
 * Only selected words are looked at (never typing, never a password box, never this app itself); nothing is sent without Send.
 */
public class Seen extends AccessibilityService {
    private final Handler h = new Handler(Looper.getMainLooper()); private WindowManager wm; private View card; private String pending, shown; private Runnable later;

    private int dp(int v) { return (int) (v * getResources().getDisplayMetrics().density + 0.5f); }

    @Override public void onAccessibilityEvent(AccessibilityEvent e) {
        if (e == null || e.getEventType() != AccessibilityEvent.TYPE_VIEW_TEXT_SELECTION_CHANGED || e.isPassword()) return;
        if (getPackageName().equals(String.valueOf(e.getPackageName()))) return;
        int a = e.getFromIndex(), b = e.getToIndex(); List<CharSequence> t = e.getText();
        if (a < 0 || b <= a || t == null || t.isEmpty() || t.get(0) == null) return;
        String all = t.get(0).toString(); if (b > all.length()) return;
        String sel = all.substring(Math.min(a, b), Math.max(a, b)).trim(); if (sel.length() < 2) return;
        pending = sel.length() > 3000 ? sel.substring(0, 3000) : sel;
        if (later != null) h.removeCallbacks(later);
        later = new Runnable() { public void run() { if (pending != null && !pending.equals(shown)) show(pending); } };
        h.postDelayed(later, 700);      // wait until the selection stops moving
    }

    private void show(final String words) {
        shown = words; hide(); if (wm == null) wm = (WindowManager) getSystemService(WINDOW_SERVICE);
        LinearLayout box = new LinearLayout(this); box.setOrientation(LinearLayout.HORIZONTAL); box.setGravity(Gravity.CENTER_VERTICAL); box.setPadding(dp(14), dp(8), dp(8), dp(8));
        GradientDrawable g = new GradientDrawable(); g.setCornerRadius(dp(16)); g.setColor(Color.WHITE); g.setStroke(dp(2), Color.parseColor("#0F766E")); box.setBackground(g);
        TextView mo = new TextView(this); mo.setText("MO "); mo.setTextColor(Color.parseColor("#0F766E")); mo.getPaint().setFakeBoldText(true); mo.setTextSize(15); box.addView(mo);
        TextView t = new TextView(this); String shortW = words.length() > 40 ? words.substring(0, 40) + "…" : words;
        t.setText("Send “" + shortW + "” to MoreOrderz?"); t.setTextColor(Color.parseColor("#1F2933")); t.setTextSize(14); t.setMaxLines(2);
        box.addView(t, new LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.WRAP_CONTENT, 1));
        Button no = new Button(this); no.setText("✕"); no.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { hide(); } });
        Button yes = new Button(this); yes.setText("Send"); yes.setTextColor(Color.WHITE); yes.setBackgroundColor(Color.parseColor("#0F766E"));
        yes.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { hide();
            startActivity(new Intent(Seen.this, Go.class).setAction(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, words).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP)); } });
        box.addView(no); box.addView(yes);
        WindowManager.LayoutParams p = new WindowManager.LayoutParams(getResources().getDisplayMetrics().widthPixels - dp(24), WindowManager.LayoutParams.WRAP_CONTENT,
            2032 /* TYPE_ACCESSIBILITY_OVERLAY */, WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE, PixelFormat.TRANSLUCENT);
        p.gravity = Gravity.BOTTOM | Gravity.CENTER_HORIZONTAL; p.y = dp(110);
        card = box; try { wm.addView(box, p); } catch (Exception x) { card = null; }
        h.postDelayed(new Runnable() { public void run() { hide(); } }, 9000);
    }

    private void hide() { if (card != null) { try { wm.removeView(card); } catch (Exception x) { } card = null; } }
    @Override public void onInterrupt() { hide(); }
    @Override public void onDestroy() { hide(); super.onDestroy(); }
}

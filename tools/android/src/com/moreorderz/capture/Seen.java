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
import android.view.accessibility.AccessibilityNodeInfo;
import android.view.accessibility.AccessibilityWindowInfo;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.TextView;
import java.util.ArrayDeque;
import java.util.List;

/**
 * Owner 04-12 21:13 / 23:48: "the moment I select something – before copying – the agent's strip comes and asks".
 * In every app, selecting words brings Android's own "Copy" menu (WhatsApp: the copy button on top after holding a message). The helper sees that
 * menu appear and at once shows "Send the selected words to MoreOrderz?" – Send → it presses Copy itself and the small MoreOrderz window opens with
 * the words (editor + where it goes). Pressing Copy yourself → "You copied – send it?". Words selected in a box → the words straight in.
 * Only the selection is looked at – never typing, never a password; nothing leaves the phone until Send.
 */
public class Seen extends AccessibilityService {
    private final Handler h = new Handler(Looper.getMainLooper()); private WindowManager wm; private View card; private Runnable scan; private long quietUntil;
    private AccessibilityNodeInfo copyBtn; private String shownKey = "";

    private int dp(int v) { return (int) (v * getResources().getDisplayMetrics().density + 0.5f); }
    private static boolean isCopy(AccessibilityNodeInfo n) {
        CharSequence t = n.getText(), d = n.getContentDescription(); String s = (t != null ? t.toString() : d != null ? d.toString() : "").trim().toLowerCase();
        return s.equals("copy") || s.equals("copy text") || s.equals("copy message") || s.equals("کاپی") || s.equals("कॉपी करें") || s.equals("कॉपी");
    }

    @Override public void onAccessibilityEvent(AccessibilityEvent e) {
        if (e == null || System.currentTimeMillis() < quietUntil) return;
        String pkg = String.valueOf(e.getPackageName()); if (getPackageName().equals(pkg) || e.isPassword()) return;
        int type = e.getEventType();
        if (type == AccessibilityEvent.TYPE_VIEW_CLICKED && e.getSource() != null && isCopy(e.getSource())) {      // he pressed Copy himself
            show("You copied it – send it to MoreOrderz?", null, null, "copied"); return; }
        if (type == AccessibilityEvent.TYPE_VIEW_TEXT_SELECTION_CHANGED) {      // words selected in a box: the words themselves
            int a = e.getFromIndex(), b = e.getToIndex(); List<CharSequence> t = e.getText();
            if (a >= 0 && b > a && t != null && !t.isEmpty() && t.get(0) != null && b <= t.get(0).length()) { String sel = t.get(0).toString().substring(a, b).trim();
                if (sel.length() >= 2) { final String w = sel.length() > 3000 ? sel.substring(0, 3000) : sel; later(new Runnable() { public void run() { show(null, w, null, "sel:" + w); } }, 700); return; } } }
        later(new Runnable() { public void run() { lookForCopyMenu(); } }, 350);      // the Copy menu of any app (selection toolbar, WhatsApp's top bar)
    }

    private void later(Runnable r, int ms) { if (scan != null) h.removeCallbacks(scan); scan = r; h.postDelayed(r, ms); }

    private void lookForCopyMenu() {
        AccessibilityNodeInfo found = null; String selected = null;
        try {
            List<AccessibilityWindowInfo> ws = getWindows(); int seen = 0;
            for (int i = 0; ws != null && i < ws.size() && i < 8 && found == null; i++) {
                AccessibilityNodeInfo root = ws.get(i).getRoot(); if (root == null || getPackageName().equals(String.valueOf(root.getPackageName()))) continue;
                ArrayDeque<AccessibilityNodeInfo> q = new ArrayDeque<AccessibilityNodeInfo>(); q.add(root);
                while (!q.isEmpty() && seen < 900) { AccessibilityNodeInfo n = q.poll(); seen++;
                    if (n.isVisibleToUser() && isCopy(n)) { found = n.isClickable() ? n : (n.getParent() != null && n.getParent().isClickable() ? n.getParent() : n); break; }
                    if (selected == null && n.getText() != null) { int s = n.getTextSelectionStart(), t = n.getTextSelectionEnd(); if (s >= 0 && t > s && t <= n.getText().length()) selected = n.getText().subSequence(s, t).toString().trim(); }
                    for (int c = 0; c < n.getChildCount(); c++) { AccessibilityNodeInfo k = n.getChild(c); if (k != null) q.add(k); } }
            }
        } catch (Exception x) { return; }
        if (found == null) { copyBtn = null; shownKey = ""; return; }      // the menu went away – next time it asks again
        copyBtn = found; String key = "menu:" + (selected != null ? selected : String.valueOf(found.getWindowId()));
        if (card == null && !key.equals(shownKey)) show(null, selected, found, key);
    }

    private void show(String title, final String words, final AccessibilityNodeInfo copy, String key) {
        shownKey = key; hide(); if (wm == null) wm = (WindowManager) getSystemService(WINDOW_SERVICE);
        LinearLayout box = new LinearLayout(this); box.setOrientation(LinearLayout.HORIZONTAL); box.setGravity(Gravity.CENTER_VERTICAL); box.setPadding(dp(14), dp(8), dp(8), dp(8));
        GradientDrawable g = new GradientDrawable(); g.setCornerRadius(dp(16)); g.setColor(Color.WHITE); g.setStroke(dp(2), Color.parseColor("#0F766E")); box.setBackground(g);
        TextView mo = new TextView(this); mo.setText("MO "); mo.setTextColor(Color.parseColor("#0F766E")); mo.getPaint().setFakeBoldText(true); mo.setTextSize(15); box.addView(mo);
        TextView t = new TextView(this); String shortW = words == null ? null : (words.length() > 40 ? words.substring(0, 40) + "…" : words);
        t.setText(title != null ? title : shortW != null ? "Send “" + shortW + "” to MoreOrderz?" : "Send the selected words to MoreOrderz?"); t.setTextColor(Color.parseColor("#1F2933")); t.setTextSize(14); t.setMaxLines(2);
        box.addView(t, new LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.WRAP_CONTENT, 1));
        Button no = new Button(this); no.setText("✕"); no.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { hide(); quietUntil = System.currentTimeMillis() + 4000; } });
        Button yes = new Button(this); yes.setText("Send"); yes.setTextColor(Color.WHITE); yes.setBackgroundColor(Color.parseColor("#0F766E"));
        yes.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { hide(); quietUntil = System.currentTimeMillis() + 3000;
            if (words != null && copy == null) { open(new Intent(Seen.this, Go.class).setAction(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, words)); return; }
            if (copy != null) { try { copy.performAction(AccessibilityNodeInfo.ACTION_CLICK); } catch (Exception x) { } }      // Copy pressed for him – the window reads it
            final String w = words; h.postDelayed(new Runnable() { public void run() {
                Intent g2 = new Intent(Seen.this, Go.class).setAction(Go.BUBBLE); if (w != null) g2.putExtra(Intent.EXTRA_TEXT, w); open(g2); } }, 350); } });
        box.addView(no); box.addView(yes);
        WindowManager.LayoutParams p = new WindowManager.LayoutParams(getResources().getDisplayMetrics().widthPixels - dp(24), WindowManager.LayoutParams.WRAP_CONTENT,
            2032 /* TYPE_ACCESSIBILITY_OVERLAY */, WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE, PixelFormat.TRANSLUCENT);
        p.gravity = Gravity.BOTTOM | Gravity.CENTER_HORIZONTAL; p.y = dp(110);
        card = box; try { wm.addView(box, p); } catch (Exception x) { card = null; }
        h.postDelayed(new Runnable() { public void run() { hide(); } }, 10000);
    }

    private void open(Intent i) { startActivity(i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP)); }
    private void hide() { if (card != null) { try { wm.removeView(card); } catch (Exception x) { } card = null; } }
    @Override public void onInterrupt() { hide(); }
    @Override public void onDestroy() { hide(); super.onDestroy(); }
}

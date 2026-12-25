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
import java.io.File;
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
    private static String said(AccessibilityNodeInfo n) { CharSequence t = n.getText(), d = n.getContentDescription(); return (t != null ? t.toString() : d != null ? d.toString() : "").trim().toLowerCase(); }
    private static boolean isCopy(AccessibilityNodeInfo n) {
        String s = said(n); return s.equals("copy") || s.equals("copy text") || s.equals("copy message") || s.equals("کاپی") || s.equals("कॉपी करें") || s.equals("कॉपी");
    }
    private static boolean isCopyImage(AccessibilityNodeInfo n) { String s = said(n); return s.equals("copy image") || s.equals("copy photo") || s.equals("copy picture"); }
    private static boolean isShare(AccessibilityNodeInfo n) { String s = said(n); return s.equals("share") || s.equals("share image") || s.equals("share photo") || s.equals("share file"); }
    private static boolean isMore(AccessibilityNodeInfo n) { String s = said(n); return s.equals("more options") || s.equals("more") || s.equals("menu"); }
    private static boolean isSelectMode(AccessibilityNodeInfo n) { String s = said(n); return s.equals("delete") || s.equals("forward") || s.equals("move to trash") || s.matches("\\d+ selected"); }
    /** Owner 25-12 (28 questions, 1 used): in a chat every file line carries its own "Forward" all the time and ⋮ always stands on top, so that was never proof of a
        selection. The bar on top has "Delete" only while something is really held down. */
    private static boolean isChat(String pkg) { return pkg.contains("whatsapp") || pkg.contains("telegram") || pkg.equals("com.tencent.mm") || pkg.endsWith(".fakechat"); }
    private static AccessibilityNodeInfo clickable(AccessibilityNodeInfo n) { for (int i = 0; n != null && i < 6; i++) { if (n.isClickable()) return n; n = n.getParent(); } return null; }
    private boolean menuLogged; private int scrolls;
    private static AccessibilityNodeInfo scrollable(AccessibilityNodeInfo n, int d) { if (n == null || d > 14) return null; if (n.isScrollable() && n.isVisibleToUser()) return n; for (int i = 0; i < n.getChildCount(); i++) { AccessibilityNodeInfo f = scrollable(n.getChild(i), d + 1); if (f != null) return f; } return null; }
    private static void menuWords(AccessibilityNodeInfo n, StringBuilder sb, int d) { if (n == null || d > 12 || sb.length() > 400) return; String w = said(n); if (!w.isEmpty() && w.length() < 30 && n.isVisibleToUser()) sb.append(w).append(" | "); for (int i = 0; i < n.getChildCount(); i++) menuWords(n.getChild(i), sb, d + 1); }
    private long autoPickUntil; private boolean viaMenu;      // ⋮ was pressed – its Share comes next      // after pressing Share for him: MoreOrderz is chosen in the share list by itself

    /** The share list is open (after our Share press): find "MoreOrderz" and press it. A ⋮ menu opened instead: press its Share first. */
    private boolean pickMoreOrderz() {
        try { for (AccessibilityWindowInfo w : getWindows()) { AccessibilityNodeInfo r = w.getRoot(); if (r == null) continue;
            if (viaMenu && !menuLogged) { menuLogged = true; StringBuilder sb = new StringBuilder(); menuWords(r, sb, 0); Log.e(this, "menu_seen", sb.indexOf("share") >= 0, sb.length() > 300 ? sb.substring(0, 300) : sb.toString()); if (sb.length() > 0 && sb.indexOf("share") < 0) viaMenu = false; }      /* no Share in it: it is already the share list – look for MoreOrderz there */      /* what the ⋮ menu offered – for the developer's report, menu words only */
            if (viaMenu) for (AccessibilityNodeInfo n : r.findAccessibilityNodeInfosByText("Share")) if (said(n).startsWith("share") && n.isVisibleToUser()) { AccessibilityNodeInfo c = clickable(n); if (c != null) { viaMenu = false; c.performAction(AccessibilityNodeInfo.ACTION_CLICK); return false; } }
            for (AccessibilityNodeInfo n : r.findAccessibilityNodeInfosByText("MoreOrderz")) {      // "MoreOrderz agent" / "MoreOrderz Capture" – any spelling
                if (!said(n).contains("moreorderz")) continue;
                AccessibilityNodeInfo c = clickable(n); if (c != null && !getPackageName().equals(String.valueOf(r.getPackageName()))) { Log.e(this, "share_pick", true, "after " + scrolls + " scrolls"); c.performAction(AccessibilityNodeInfo.ACTION_CLICK); return true; } } }
            /* owner 11-12 03:59: the share list opened but MoreOrderz was further down / to the right – the list is scrolled and looked at again */
            if (!viaMenu && scrolls < 8) { for (AccessibilityWindowInfo w : getWindows()) { AccessibilityNodeInfo r = w.getRoot(); if (r == null || getPackageName().equals(String.valueOf(r.getPackageName()))) continue;
                    AccessibilityNodeInfo sc = scrollable(r, 0); if (sc != null) { if (scrolls == 0) { StringBuilder sb = new StringBuilder(); menuWords(r, sb, 0); Log.e(this, "share_list", false, String.valueOf(r.getPackageName()) + " : " + (sb.length() > 300 ? sb.substring(0, 300) : sb)); }
                        scrolls++; sc.performAction(AccessibilityNodeInfo.ACTION_SCROLL_FORWARD); break; } } }
        } catch (Exception e) { }
        return false;
    }

    @Override public void onAccessibilityEvent(AccessibilityEvent e) {
        if (e == null) return;
        if (autoPickUntil > System.currentTimeMillis()) { if (pickMoreOrderz()) autoPickUntil = 0; return; }
        if (System.currentTimeMillis() < quietUntil) return;
        String pkg = String.valueOf(e.getPackageName()); if (getPackageName().equals(pkg) || e.isPassword() || Look.never(this, pkg)) return; if (!"android".equals(pkg) && !"com.android.systemui".equals(pkg)) lastPkg = pkg;
        int type = e.getEventType();
        if (type == AccessibilityEvent.TYPE_VIEW_LONG_CLICKED) { String w = longest(e.getSource(), 0); if (w.isEmpty() && e.getText() != null) for (CharSequence c : e.getText()) if (c != null && c.length() > w.length()) w = c.toString().trim(); held = w.length() >= 2 ? w.length() > 3000 ? w.substring(0, 3000) : w : null; heldAt = System.currentTimeMillis(); }
        if (type == AccessibilityEvent.TYPE_VIEW_CLICKED && e.getSource() != null && isCopy(e.getSource())) {      // he pressed Copy himself
            show("You copied it – send it to MoreOrderz?", null, null, "copied"); return; }
        if (type == AccessibilityEvent.TYPE_VIEW_TEXT_SELECTION_CHANGED) {      // words selected in a box: the words themselves
            int a = e.getFromIndex(), b = e.getToIndex(); List<CharSequence> t = e.getText();
            if (a >= 0 && b > a && t != null && !t.isEmpty() && t.get(0) != null && b <= t.get(0).length()) { String sel = t.get(0).toString().substring(a, b).trim();
                if (sel.length() >= 2) { final String w = sel.length() > 3000 ? sel.substring(0, 3000) : sel; later(new Runnable() { public void run() { show(null, w, null, "sel:" + w); } }, 700); return; } } }
        later(new Runnable() { public void run() { lookForCopyMenu(); } }, 350);      // the Copy menu of any app (selection toolbar, WhatsApp's top bar)
    }

    /** The words of the thing he held down (the longest text in it) – looked at only then. */
    private String held; private long heldAt;
    private static String longest(AccessibilityNodeInfo n, int d) { if (n == null || d > 8 || n.isPassword()) return ""; String w = n.getText() == null ? "" : n.getText().toString().trim(); for (int i = 0; i < n.getChildCount() && i < 40; i++) { String k = longest(n.getChild(i), d + 1); if (k.length() > w.length()) w = k; } return w; }
    private void later(Runnable r, int ms) { if (scan != null) h.removeCallbacks(scan); scan = r; h.postDelayed(r, ms); }

    private void lookForCopyMenu() {
        AccessibilityNodeInfo found = null, copyImg = null, share = null, more = null; boolean selMode = false, picked = false, chat = false; String selected = null, fileName = null;
        try {
            List<AccessibilityWindowInfo> ws = getWindows(); int seen = 0;
            for (int i = 0; ws != null && i < ws.size() && i < 8; i++) {
                AccessibilityNodeInfo root = ws.get(i).getRoot(); if (root == null || getPackageName().equals(String.valueOf(root.getPackageName()))) continue;
                if (isChat(String.valueOf(root.getPackageName()))) chat = true; ArrayDeque<AccessibilityNodeInfo> q = new ArrayDeque<AccessibilityNodeInfo>(); q.add(root);
                while (!q.isEmpty() && seen < 900) { AccessibilityNodeInfo n = q.poll(); seen++;
                    if (found == null && n.isVisibleToUser() && isCopy(n)) { found = n.isClickable() ? n : (n.getParent() != null && n.getParent().isClickable() ? n.getParent() : n); }
                    if (n.isVisibleToUser()) { if (copyImg == null && isCopyImage(n)) copyImg = clickable(n); if (share == null && isShare(n)) share = clickable(n); if (!selMode && isSelectMode(n)) selMode = true; if (!picked) { String w = said(n); picked = w.equals("delete") || w.matches("\\d+ selected"); } if (more == null && isMore(n)) more = clickable(n); }
                    if (fileName == null && n.isVisibleToUser() && n.getText() != null && n.getText().toString().trim().matches("(?i).{1,120}\\.(pdf|docx?|xlsx?|csv|txt|jpe?g|png|heic|webp)")) fileName = n.getText().toString().trim();      /* 17.2: the file's own name on the screen says what it is */
                    if (selected == null && n.getText() != null) { int s = n.getTextSelectionStart(), t = n.getTextSelectionEnd(); if (s >= 0 && t > s && t <= n.getText().length()) selected = n.getText().subSequence(s, t).toString().trim(); }
                    for (int c = 0; c < n.getChildCount(); c++) { AccessibilityNodeInfo k = n.getChild(c); if (k != null) q.add(k); } }
            }
        } catch (Exception x) { return; }
        if (chat && !picked) selMode = false;      // nothing is held down in the chat
        if (found == null && copyImg != null) {      // a picture held down (Chrome, Gmail…): "Copy image" → the window takes the picture from the clipboard
            String key = "img:" + copyImg.getWindowId(); if (card == null && !key.equals(shownKey)) showItem("Picture – send it to MoreOrderz?", copyImg, false, key); return; }
        if (found == null && share != null && selMode) {      // something selected that has no Copy – a photo, a PDF, a file, a WhatsApp picture or document: the agent shares it into MoreOrderz itself
            String key = "share:" + share.getWindowId() + ":" + fileName; if (card == null && !key.equals(shownKey)) { lastFile = fileName; showItem(askFor(fileName), share, true, key); } return; }
        if (found == null && share == null && selMode && picked && chat && more != null) {      // WhatsApp: a picture / PDF / document held down – Share sits inside ⋮; the agent opens ⋮ and presses Share for him
            String key = "more:" + more.getWindowId() + ":" + fileName; if (card == null && !key.equals(shownKey)) { lastFile = fileName; showItem(askFor(fileName), more, true, key); } return; }
        if (found == null && selMode && !"nomatch".equals(shownKey)) { shownKey = "nomatch"; Log.e(this, "select_no_match", false, lastPkg + " share=" + (share != null) + " more=" + (more != null) + " copyImg=" + (copyImg != null)); }
        if (found == null) { copyBtn = null; if (shownKey.startsWith("menu:") || shownKey.startsWith("img:") || shownKey.startsWith("share:") || shownKey.startsWith("more:")) Agent.unhint(); if (!"nomatch".equals(shownKey)) shownKey = ""; return; }      // the menu went away – next time it asks again
        if (selected == null && System.currentTimeMillis() - heldAt < 6000) selected = held;      // a message held down in a chat: its own words, so they are there also when the Copy button has gone
        copyBtn = found; String key = "menu:" + (selected != null ? selected : String.valueOf(found.getWindowId()));
        if (card == null && !key.equals(shownKey)) show(null, selected, found, key);
    }

    @Override protected void onServiceConnected() { super.onServiceConnected(); Log.e(this, "seen_on", true, "accessibility connected"); }

    private String lastPkg; private static String cut(String w) { w = w.replace('\n', ' '); return w.length() > 34 ? w.substring(0, 34) + "…" : w; }
    /** Words: taken straight in, or that app's own Copy is pressed for him and the window reads it. */
    private void takeWords(final String words, final AccessibilityNodeInfo copy) { hide(); quietUntil = System.currentTimeMillis() + 3000; boolean took = false;
        if (copy != null) try { copy.refresh(); took = copy.performAction(AccessibilityNodeInfo.ACTION_CLICK); } catch (Exception x) { }
        if (copy != null && !took && words == null) { Log.e(this, "words_gone", false, ""); android.widget.Toast.makeText(this, "They are not selected any more – select them once more.", android.widget.Toast.LENGTH_LONG).show(); return; }      // 26-12: never the words of an earlier Copy in their place
        if (words != null && !took) { open(new Intent(Seen.this, SendTo.class).setAction(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, words)); return; }
        h.postDelayed(new Runnable() { public void run() { Intent g2 = new Intent(Seen.this, SendTo.class).setAction(Go.BUBBLE); if (words != null) g2.putExtra(Intent.EXTRA_TEXT, words); open(g2); } }, 350); }

    /** Into the basket. Words we know go in as they are; in a chat (several messages may be held) and where we do not know them, that app's own Copy is pressed and read by a window nobody sees. */
    private void grab(final String words, AccessibilityNodeInfo copy, boolean copied, boolean chat) {
        quietUntil = System.currentTimeMillis() + 2500; final String from = lastPkg == null ? "" : Look.app(this, lastPkg); boolean took = copied;
        if (!took && copy != null && (words == null || chat)) try { copy.refresh(); took = copy.performAction(AccessibilityNodeInfo.ACTION_CLICK); } catch (Exception x) { }
        if (!took) { if (words != null) Tray.words(this, words, from); else { Log.e(this, "take", false, "words gone " + from); Tray.say(this, "They are not selected any more – select them once more."); } return; }
        h.postDelayed(new Runnable() { public void run() { Intent g = new Intent(Seen.this, Clip.class).setAction(Clip.TAKE).putExtra("from", from); if (words != null) g.putExtra("known", words); open(g); } }, copied ? 0 : 350); }

    private void show(String title, final String words, final AccessibilityNodeInfo copy, final String key) { final String app = lastPkg;
        if (Look.quiet(this)) { shownKey = key; Agent.hint("📝", words != null ? "“" + cut(words) + "”" : "copied".equals(key) ? "What you copied" : "The selected words", lastPkg, words == null && copy != null, new Runnable() { public void run() { takeWords(words, copy); } }, new Runnable() { public void run() { grab(words, copy, "copied".equals(key), isChat(String.valueOf(app))); } }); return; }
        Log.e(this, "strip", true, key.replaceAll("^(sel|menu):.*", "$1") + " · " + (title != null ? title : "words"));
        shownKey = key; hide(); if (wm == null) wm = (WindowManager) getSystemService(WINDOW_SERVICE);
        LinearLayout box = new LinearLayout(this); box.setOrientation(LinearLayout.HORIZONTAL); box.setGravity(Gravity.CENTER_VERTICAL); box.setPadding(dp(14), dp(8), dp(8), dp(8));
        GradientDrawable g = new GradientDrawable(); g.setCornerRadius(dp(16)); g.setColor(Color.WHITE); g.setStroke(dp(2), Color.parseColor("#0F766E")); box.setBackground(g);
        android.widget.ImageView mo = new android.widget.ImageView(this); mo.setImageResource(R.drawable.mo_seal); LinearLayout.LayoutParams ml = new LinearLayout.LayoutParams(dp(26), dp(26)); ml.rightMargin = dp(8); box.addView(mo, ml);
        TextView t = new TextView(this); String shortW = words == null ? null : (words.length() > 40 ? words.substring(0, 40) + "…" : words);
        t.setText(title != null ? title : shortW != null ? "Send “" + shortW + "” to MoreOrderz?" : "Send the selected words to MoreOrderz?"); t.setTextColor(Color.parseColor("#1F2933")); t.setTextSize(Look.text(this) - 1); t.setMaxLines(2);
        box.addView(t, new LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.WRAP_CONTENT, 1));
        Button no = new Button(this); no.setText("✕"); no.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { hide(); quietUntil = System.currentTimeMillis() + 4000; } });
        Button yes = new Button(this); yes.setText("Send"); yes.setTextColor(Color.WHITE); yes.setBackgroundColor(Color.parseColor("#0F766E"));
        yes.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { takeWords(words, copy); } });
        box.addView(no); box.addView(yes);
        WindowManager.LayoutParams p = new WindowManager.LayoutParams(getResources().getDisplayMetrics().widthPixels - dp(24), WindowManager.LayoutParams.WRAP_CONTENT,
            2032 /* TYPE_ACCESSIBILITY_OVERLAY */, WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE, PixelFormat.TRANSLUCENT);
        Look.place(this, p);
        card = box; try { wm.addView(box, p); } catch (Exception x) { card = null; }
        h.postDelayed(new Runnable() { public void run() { hide(); } }, Look.secs(Seen.this) * 1000L);
    }

    /** A picture / file / message card: Send → the agent presses that app's own Copy image or Share for him; with Share, MoreOrderz is chosen in the list by itself. */
    private void showItem(String title, final AccessibilityNodeInfo btn, final boolean viaShare, String key) {
        final String file = lastFile; if (Look.quiet(this)) { shownKey = key; Agent.hint(viaShare ? "📄" : "🖼", !viaShare ? "This picture" : file != null ? file : "The selected file (choose it once more)", lastPkg, !viaShare || file == null, new Runnable() { public void run() { lastFile = file; takeItem(btn, viaShare); } }, new Runnable() { public void run() { grabItem(btn, viaShare, file); } }); if (viaShare && file == null) Log.e(this, "file_unnamed", false, String.valueOf(lastPkg)); return; }
        show(title, null, null, key);
        if (card == null) return; final View yes = ((LinearLayout) card).getChildAt(((LinearLayout) card).getChildCount() - 1);
        yes.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { takeItem(btn, viaShare); } });
    }
    /** Into the basket: a file by its name from the phone itself; a picture by that app's Copy image; one without a name is chosen in the phone's own list. */
    private void grabItem(final AccessibilityNodeInfo btn, boolean viaShare, final String file) {
        quietUntil = System.currentTimeMillis() + 2500; final String from = lastPkg == null ? "" : Look.app(this, lastPkg);
        if (!viaShare) { boolean took = false; try { btn.refresh(); took = btn.performAction(AccessibilityNodeInfo.ACTION_CLICK); } catch (Exception x) { } if (took) { h.postDelayed(new Runnable() { public void run() { open(new Intent(Seen.this, Clip.class).setAction(Clip.TAKE).putExtra("from", from)); } }, 500); return; } }
        if (file == null) { open(new Intent(this, Go.class).setAction(Go.PICK).setType(viaShare ? "*/*" : "image/*").putExtra("again", true).putExtra("many", true).putExtra("tray", true)); return; }
        new Thread(new Runnable() { public void run() { File f = findFile(file); final android.net.Uri u = f != null ? android.net.Uri.fromFile(f) : fromStore(Seen.this, file); h.post(new Runnable() { public void run() {
            if (u != null) Tray.take(Seen.this, u, file, mimeOf(file), from, "", null); else { Log.e(Seen.this, "take", false, "not found " + from + " " + lastLook); open(new Intent(Seen.this, Go.class).setAction(Go.PICK).putExtra(Intent.EXTRA_TITLE, file).setType(mimeOf(file)).putExtra("tray", true)); } } }); } }).start(); }
    private void takeItem(final AccessibilityNodeInfo btn, final boolean viaShare) { hide(); quietUntil = System.currentTimeMillis() + 5000;
            /* 17.2 (owner 10-12 23:32): a selected FILE goes in as the file itself – the app's own Share is pressed and "MoreOrderz agent" is chosen in the list
               by itself; never the "share one app / entire screen" question (a picture of the screen stays on the bubble: 📸 This screen). */
            /* owner 11-12 02:41: in WhatsApp the ⋮ menu opened and stopped there – first the file itself is looked for by its name (WhatsApp Documents,
               Downloads, Documents, pictures) and handed straight to the window; the app's own Share is only the second way */
            if (viaShare && lastFile != null) { File f = findFile(lastFile); android.net.Uri mu = f == null ? fromStore(Seen.this, lastFile) : null;
                Log.e(Seen.this, "file_direct", f != null || mu != null, lastFile.replaceAll("[^A-Za-z0-9._-]", "_") + " " + lastLook + " store=" + (mu != null) + " near=" + near);
                if (f != null || mu != null) { final android.net.Uri u = f != null ? android.net.Uri.fromFile(f) : mu; final String mt = mimeOf(lastFile); h.postDelayed(new Runnable() { public void run() { open(new Intent(Seen.this, SendTo.class).setAction(Intent.ACTION_SEND).putExtra(Intent.EXTRA_STREAM, u).setType(mt).addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)); } }, 300); return; }
                /* owner 11-12 16:07: never the share list – when the file cannot be taken by itself, the MoreOrderz window opens with the phone's own file picker (Recent first), the file named on top */
                final String nm = lastFile; h.postDelayed(new Runnable() { public void run() { open(new Intent(Seen.this, Go.class).setAction(Go.PICK).putExtra(Intent.EXTRA_TITLE, nm).setType(mimeOf(nm))); } }, 250); return; }
            if (viaShare) { h.postDelayed(new Runnable() { public void run() { open(new Intent(Seen.this, Go.class).setAction(Go.PICK).setType("*/*").putExtra("again", true)); } }, 250); return; }      // owner 11-12 16:07: never another app's Share / share list
            try { btn.performAction(AccessibilityNodeInfo.ACTION_CLICK); } catch (Exception x) { }
            if (viaShare) { menuLogged = false; scrolls = 0; viaMenu = isMore(btn) || said(btn).isEmpty(); autoPickUntil = System.currentTimeMillis() + 12000; h.postDelayed(new Runnable() { public void run() { if (autoPickUntil > 0 && pickMoreOrderz()) autoPickUntil = 0; } }, 900); }
            else h.postDelayed(new Runnable() { public void run() { open(new Intent(Seen.this, SendTo.class).setAction(Go.BUBBLE)); } }, 400);
    }

    private String lastFile;
    private static final String[] PLACES = { "Android/media/com.whatsapp/WhatsApp/Media", "Android/media/com.whatsapp.w4b/WhatsApp Business/Media", "WhatsApp/Media", "Download", "Documents", "DCIM", "Pictures", "Telegram" };
    /** The newest file with exactly this name in the usual places (3 folders deep). Needs file access (step 2 / 5 on the app's screen). */
    static String lastLook = "";
    static File findFile(String name) {
        File root = android.os.Environment.getExternalStorageDirectory(); File best = null; int places = 0;
        String alt = name.replaceAll("_\\d{6}_\\d{6}(\\.[A-Za-z0-9]+)$", "$1");      // a copy named "…_261210_211436.pdf" – the original name too
        java.util.List<File> dirs = new java.util.ArrayList<File>(); for (String p : PLACES) dirs.add(new File(root, p));
        File[] media = new File(root, "Android/media").listFiles(); if (media != null) for (File m : media) dirs.add(m);      // every app's shared media folder
        for (File d : dirs) { if (!d.isDirectory()) continue; places++; best = newer(best, look(d, name, 0)); if (!alt.equals(name)) best = newer(best, look(d, alt, 0)); }
        if (best == null) for (File d : dirs) { if (d.isDirectory()) best = newer(best, lookLike(d, stem(alt), ext(name), 0)); }      // the same name with a WhatsApp tail: "invoice-UK (1).pdf", "invoice-UK-1.pdf", "invoice-UK_261210_150134.pdf"
        lastLook = "root_list=" + (root.list() != null) + " places=" + places + " media=" + (media == null ? -1 : media.length) + " found=" + (best != null);
        return best != null && best.canRead() ? best : null;
    }
    private static File look(File d, String name, int depth) {
        File[] fs = d.listFiles(); if (fs == null) return null; File best = null;
        for (File f : fs) { if (f.isFile() && f.getName().equalsIgnoreCase(name)) best = newer(best, f); else if (f.isDirectory() && depth < 4 && !f.getName().startsWith(".")) best = newer(best, look(f, name, depth + 1)); }
        return best;
    }
    static String near = "";
    static String stem(String n) { int i = n.lastIndexOf('.'); return (i > 0 ? n.substring(0, i) : n).toLowerCase(); }
    static String ext(String n) { int i = n.lastIndexOf('.'); return i > 0 ? n.substring(i).toLowerCase() : ""; }
    /** A file whose name starts with the same words and has the same ending, changed in the last 30 days. */
    private static File lookLike(File d, String stem, String ext, int depth) {
        File[] fs = d.listFiles(); if (fs == null || stem.length() < 3) return null; File best = null; long since = System.currentTimeMillis() - 30L * 86400000L;
        for (File f : fs) { String n = f.getName().toLowerCase();
            if (f.isFile() && n.startsWith(stem) && n.endsWith(ext) && f.lastModified() > since) best = newer(best, f);
            else if (f.isDirectory() && depth < 5 && !n.startsWith(".")) best = newer(best, lookLike(f, stem, ext, depth + 1)); }
        return best;
    }
    /** Android's own file index (MediaStore) – WhatsApp Business keeps its documents where only the index may see them. */
    static android.net.Uri fromStore(android.content.Context c, String name) {
        near = "";
        try { android.net.Uri all = android.provider.MediaStore.Files.getContentUri("external"); String alt = name.replaceAll("_\\d{6}_\\d{6}(\\.[A-Za-z0-9]+)$", "$1");
            String[] tries = { name, alt, stem(alt) + "%" + ext(name) };
            for (String t : tries) { android.database.Cursor k = c.getContentResolver().query(all, new String[] { "_id", "_display_name", "relative_path" }, "_display_name LIKE ?", new String[] { t }, "date_modified DESC");
                if (k == null) continue; try { if (k.moveToFirst()) { near = String.valueOf(k.getString(2)).replaceAll("[^A-Za-z0-9/ ._-]", "_"); return android.content.ContentUris.withAppendedId(all, k.getLong(0)); } } finally { k.close(); } }
            android.database.Cursor k = c.getContentResolver().query(all, new String[] { "_display_name", "relative_path" }, "_display_name LIKE ?", new String[] { "%" + ext(name) }, "date_modified DESC");      // what the index has lately – for the report only
            if (k != null) { try { int i = 0; StringBuilder sb = new StringBuilder(); while (k.moveToNext() && i++ < 3) sb.append(k.getString(1)).append(k.getString(0).replaceAll("[0-9]", "9")).append(" ; "); near = sb.toString().replaceAll("[^A-Za-z0-9/ ._;-]", "_"); } finally { k.close(); } }
        } catch (Exception x) { near = "err " + x.getClass().getSimpleName(); }
        return null;
    }
    private static File newer(File a, File b) { return a == null ? b : b == null ? a : (b.lastModified() > a.lastModified() ? b : a); }
    static String mimeOf(String n) { String e = n.substring(n.lastIndexOf('.') + 1).toLowerCase();
        return e.equals("pdf") ? "application/pdf" : e.equals("docx") ? "application/vnd.openxmlformats-officedocument.wordprocessingml.document" : e.equals("doc") ? "application/msword"
            : e.equals("xlsx") ? "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" : e.equals("xls") ? "application/vnd.ms-excel" : e.equals("csv") ? "text/csv" : e.equals("txt") ? "text/plain"
            : e.equals("png") ? "image/png" : e.equals("webp") ? "image/webp" : e.startsWith("jp") ? "image/jpeg" : "application/octet-stream"; }

    /** "PDF – invoice_123.pdf – send it to MoreOrderz?" */
    private static String askFor(String f) {
        if (f == null) return "Selected file – send it to MoreOrderz?";
        String e = f.substring(f.lastIndexOf('.') + 1).toLowerCase();
        String k = e.equals("pdf") ? "PDF" : e.startsWith("doc") ? "Word file" : e.startsWith("xls") ? "Excel sheet" : e.equals("csv") ? "CSV sheet" : e.equals("txt") ? "Text file" : "Picture";
        return k + " – " + (f.length() > 40 ? f.substring(0, 37) + "…" : f) + " – send it to MoreOrderz?";
    }

    private void open(Intent i) { startActivity(i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP)); }
    private void hide() { if (card != null) { try { wm.removeView(card); } catch (Exception x) { } card = null; } }
    @Override public void onInterrupt() { hide(); }
    @Override public void onDestroy() { hide(); super.onDestroy(); }
}

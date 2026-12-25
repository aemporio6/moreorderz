package com.moreorderz.capture;

import android.app.Activity;
import android.content.Intent;
import android.graphics.Color;
import android.os.Bundle;
import android.os.Handler;
import android.view.View;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.TextView;
import java.text.SimpleDateFormat;
import java.util.ArrayList;
import java.util.Date;
import java.util.HashSet;
import java.util.List;
import java.util.Locale;
import java.util.Set;

/**
 * Owner 26-12 03:50: ONE screen for everything of the phone. On top what he took (the basket) with one Send for all; under it what is new on this phone, what he had
 * in his hand and did not take, and what he sent. Nothing leaves the phone before Send › Yes; then 10 seconds Undo; later Take it back – both bring it back in here.
 */
public class Basket extends Activity {
    private LinearLayout l, foot; private ScrollView s; private final Handler h = new Handler();
    private int dp(int v) { return (int) (v * getResources().getDisplayMetrics().density + 0.5f); }

    @Override protected void onCreate(Bundle b) { super.onCreate(b); setTitle("Basket"); final android.content.SharedPreferences sp = getSharedPreferences("mo", 0); if (!sp.getBoolean("guide", false)) { sp.edit().putBoolean("guide", true).apply(); h.postDelayed(new Runnable() { public void run() { if (!isFinishing()) guide(); } }, 400); }
        LinearLayout page = new LinearLayout(this); page.setOrientation(LinearLayout.VERTICAL); page.setBackgroundColor(Color.WHITE); l = new LinearLayout(this); l.setOrientation(LinearLayout.VERTICAL); l.setPadding(dp(14), dp(16), dp(14), dp(20)); s = new ScrollView(this); s.addView(l); page.addView(s, new LinearLayout.LayoutParams(-1, 0, 1));
        foot = new LinearLayout(this); foot.setOrientation(LinearLayout.VERTICAL); foot.setPadding(dp(14), dp(6), dp(14), dp(10)); foot.setBackgroundColor(Color.parseColor("#EEF6F4")); page.addView(foot, new LinearLayout.LayoutParams(-1, -2)); setContentView(page); }
    @Override protected void onResume() { super.onResume(); seen = true; Agent.cover(Basket.this, true); Out.watch.add(tick); Brief.watch.add(read); Tray.watch.add(read); Tray.tidy(this); Papers.scan(this); Out.soon(this, 0); draw(); Agent.papers(this); }

    @Override protected void onPause() { seen = false; Out.watch.remove(tick); Brief.watch.remove(read); Tray.watch.remove(read); h.removeCallbacks(tick); h.removeCallbacks(later); Agent.cover(Basket.this, false); super.onPause(); }
    /* one paper was read: its line comes in – at most twice a second, so the list does not jump */
    private final Runnable later = new Runnable() { public void run() { if (seen && !isFinishing()) draw(); } }, read = new Runnable() { public void run() { h.removeCallbacks(later); h.postDelayed(later, 500); } };
    private TextView text(String t, int size, String col, boolean bold) { TextView v = new TextView(this); v.setText(t); v.setTextSize(size); v.setTextColor(Color.parseColor(col)); v.getPaint().setFakeBoldText(bold); v.setPadding(0, dp(4), 0, dp(4)); l.addView(v); return v; }
    private Button btn(String t, boolean main, View.OnClickListener on) { Button b = new Button(this); b.setText(t); b.setAllCaps(false); b.setTextSize(16); b.setOnClickListener(on); if (main) { b.setTextColor(Color.WHITE); b.setBackgroundColor(Color.parseColor("#0F766E")); }
        LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT); p.topMargin = dp(10); l.addView(b, p); return b; }

    private final java.util.LinkedHashMap<String, String> gone = new java.util.LinkedHashMap<String, String>(); private boolean showSent, showSeen, showNew = true, seen; private int dest;      // dest: where to – pressed, then asked once more
    private final Runnable tick = new Runnable() { public void run() { if (isFinishing() || !seen) return; if (clock != null && sig().equals(sig)) { clock.setText(secs()); h.removeCallbacks(this); h.postDelayed(this, 1000); } else if (clock == null && sig().equals(sig)) h.postDelayed(this, 3000); else draw(); } };
    private TextView clock; private String sig = ""; private String sig() { StringBuilder b = new StringBuilder(); for (Out.I i : Out.all(this)) b.append(i.id).append(i.due > 0).append(SendTo.status(i)); return b.append(Papers.waiting(this).size()).append('/').append(Tray.size(this)).toString(); }      // built anew only when something changed
    private String secs() { long left = 0; int n = 0; for (Out.I i : Out.all(this)) if (i.due > 0 && i.open()) { n++; left = Math.max(left, i.due - System.currentTimeMillis()); } return n + (n == 1 ? " goes in " : " go in ") + (Math.max(0, left) + 999) / 1000 + " seconds"; }

    private void draw() {
        h.removeCallbacks(tick); final int y = s.getScrollY(); s.post(new Runnable() { public void run() { s.scrollTo(0, y); } }); clock = null; sig = sig(); l.removeAllViews(); foot.removeAllViews();      // it stays where he was reading
        final boolean two = MyTool.open(this); final List<Tray.T> ts = Tray.all(this); java.util.Collections.sort(ts, new java.util.Comparator<Tray.T>() { public int compare(Tray.T a, Tray.T b) { int o = a.order.isEmpty() == b.order.isEmpty() ? a.order.compareTo(b.order) : a.order.isEmpty() ? 1 : -1; return o != 0 ? o : a.at < b.at ? 1 : a.at > b.at ? -1 : 0; } });      // tidy: by order, the newest first
        LinearLayout top = new LinearLayout(this); top.setGravity(android.view.Gravity.CENTER_VERTICAL); LinearLayout back = l; l = top; TextView hd = text(ts.isEmpty() ? "Basket is empty" : "Basket · " + ts.size() + (ts.size() == 1 ? " thing" : " things"), 21, "#0F766E", true); hd.setLayoutParams(new LinearLayout.LayoutParams(0, -2, 1)); l = back;
        Button q1 = small("?", "#0F766E"), q2 = small("⚙", "#0F766E"); q1.setContentDescription("How it works"); q2.setContentDescription("Settings"); q1.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { guide(); } }); q2.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { startActivity(new Intent(Basket.this, Start.class)); } }); top.addView(q1, new LinearLayout.LayoutParams(dp(48), dp(48))); top.addView(q2, new LinearLayout.LayoutParams(dp(48), dp(48))); l.addView(top);
        if (!Door.open(this)) { text("This phone is not connected to MoreOrderz yet. Press the button, sign in once in the small window, then come back.", 15, "#B7791F", false); btn("Connect this phone", true, new View.OnClickListener() { public void onClick(View v) { startActivity(new Intent(Basket.this, Go.class).setAction(Go.CONNECT)); } }); }
        adds(); boolean moving = sent(true);
        String last = null; int go = 0; for (final Tray.T t : ts) { if (!t.order.isEmpty() ? !t.order.equals(last) : last != null && !last.isEmpty()) text(t.order.isEmpty() ? "No order chosen" : "Order " + t.order, 15, "#52606D", true); last = t.order; if (!t.off) go++; thing(t, two); }
        if (ts.isEmpty()) text("Select something in any app – a message, a number, a file – or take a screenshot, then tap the round logo once. It lies here until you send it.", 15, "#52606D", false);
        news(two); lately(); if (!moving) sent(false); btn("Close", false, new View.OnClickListener() { public void onClick(View v) { finish(); } }); foot(ts, go, two); if (moving) h.postDelayed(tick, 1000);
    }

    /** Files · Pictures · Screen · Copied – every way in, one press. */
    private void adds() { LinearLayout r = new LinearLayout(this); String[][] a = { { "📁\nFiles", "file" }, { "🖼\nPictures", "pic" }, { "📸\nScreen", "shot" }, { "📋\nCopied", "clip" } };
        for (final String[] x : a) { Button b = small(x[0], "#1F2933"); b.setMaxLines(2); b.setContentDescription("Add: " + x[0].substring(x[0].indexOf('\n') + 1)); b.setPadding(0, dp(4), 0, dp(4)); b.setOnClickListener(new View.OnClickListener() { public void onClick(View v) {
                if ("clip".equals(x[1])) { copied(); return; } if ("shot".equals(x[1])) { finish(); final android.content.Context c = getApplicationContext(); new Handler().postDelayed(new Runnable() { public void run() { c.startActivity(new Intent(c, Shot.class).putExtra("tray", true).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)); } }, 500); return; }      // this window goes first, so the picture shows what was behind it
                startActivity(new Intent(Basket.this, Go.class).setAction(Go.PICK).setType("pic".equals(x[1]) ? "image/*" : "*/*").putExtra("many", true).putExtra("tray", true).putExtra("from", "pic".equals(x[1]) ? "Pictures" : "Files")); } }); LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(0, dp(62), 1); r.addView(b, p); } l.addView(r); }
    private void copied() { try { android.content.ClipData cd = ((android.content.ClipboardManager) getSystemService(CLIPBOARD_SERVICE)).getPrimaryClip(); if (cd != null && cd.getItemCount() > 0) { android.content.ClipData.Item it = cd.getItemAt(0); if (it.getUri() != null && String.valueOf(getContentResolver().getType(it.getUri())).startsWith("image/")) { Tray.take(this, it.getUri(), null, null, "Copied", "", null); return; } CharSequence w = it.coerceToText(this); if (w != null && w.toString().startsWith("mytoolbasket://")) w = ""; if (w != null && !w.toString().trim().isEmpty()) { Tray.words(this, w.toString(), "Copied"); return; } } } catch (Exception e) { } Tray.say(this, "Nothing is copied yet."); }

    private LinearLayout box(boolean on) { LinearLayout c = new LinearLayout(this); c.setOrientation(LinearLayout.VERTICAL); c.setPadding(dp(10), dp(8), dp(10), dp(8)); android.graphics.drawable.GradientDrawable bg = new android.graphics.drawable.GradientDrawable(); bg.setCornerRadius(dp(14)); bg.setColor(Color.parseColor(on ? "#EEF6F4" : "#FFFFFF")); bg.setStroke(dp(on ? 2 : 1), Color.parseColor(on ? "#0F766E" : "#CBD5D1")); c.setBackground(bg); LinearLayout.LayoutParams cp = new LinearLayout.LayoutParams(-1, -2); cp.topMargin = dp(8); l.addView(c, cp); return c; }
    private void act(LinearLayout b, String t, String say, View.OnClickListener on) { Button x = small(t, "#52606D"); x.setBackgroundColor(Color.TRANSPARENT); x.setContentDescription(say); x.setOnClickListener(on); x.setPadding(dp(6), 0, dp(6), 0); x.setMinWidth(dp(48)); x.setMinimumWidth(dp(48)); b.addView(x); }

    /** One thing in the basket: a tick (goes / stays), what it is, where it came from; Order · Look · Take out. */
    private void thing(final Tray.T t, final boolean two) {
        final java.io.File f = t.path.isEmpty() ? null : new java.io.File(t.path); if (f != null) Brief.want(this, t.id, f, t.name); final String[] g = Tray.says(this, t); LinearLayout c = box(!t.off), r = new LinearLayout(this), w = new LinearLayout(this), back = l; w.setOrientation(LinearLayout.VERTICAL);
        android.widget.CheckBox k = new android.widget.CheckBox(this); k.setChecked(!t.off); k.setContentDescription((t.off ? "Stays: " : "Goes: ") + t.name); k.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { t.off = !t.off; dest = 0; Tray.put(Basket.this, t); draw(); } }); r.addView(k); l = w;
        boolean words = f == null; text(words ? g[0] + (g[1].isEmpty() ? "" : " · " + g[1]) : g[0].isEmpty() ? t.name : g[0], 16, "#1F2933", true).setMaxLines(3);
        if (words && !t.text.trim().equals(g[1])) text("“" + (t.text.length() > 160 ? t.text.substring(0, 160) + "…" : t.text) + "”", 14, "#1F2933", false).setMaxLines(4); else if (!words && !g[1].isEmpty()) text(g[1], 14, "#0F766E", true).setMaxLines(3); else if (!words && Brief.got(this, t.id) == null && Brief.can(t.name, f.length())) text("Reading it…", 13, "#52606D", false);
        text((words || g[0].isEmpty() ? "" : t.name + "\n") + new SimpleDateFormat("d MMM HH:mm", Locale.ENGLISH).format(new Date(t.at)) + (t.from.isEmpty() ? "" : " · from " + t.from) + (t.note.isEmpty() ? "" : "\nNote: " + t.note), 12, "#52606D", false).setMaxLines(4); l = back; r.addView(w, new LinearLayout.LayoutParams(0, -2, 1));
        if (f != null && (t.name.toLowerCase().endsWith(".pdf") || t.mime.startsWith("image/"))) r.addView(thumb(t.id, f, t.mime.startsWith("image/")), new LinearLayout.LayoutParams(dp(54), dp(74))); c.addView(r);
        LinearLayout b = new LinearLayout(this); b.setGravity(android.view.Gravity.END); if (two) { act(b, t.order.isEmpty() ? "Order" : "Order ✓", "Order of " + t.name, new View.OnClickListener() { public void onClick(View v) { SendTo.orders(Basket.this, new SendTo.Text() { public void got(String o) { t.order = o; Tray.put(Basket.this, t); draw(); } }); } });
            act(b, "What · Note", "What is " + t.name, new View.OnClickListener() { public void onClick(View v) { more(t); } }); }
        if (f != null) act(b, "👁 Look", "Look at " + t.name, new View.OnClickListener() { public void onClick(View v) { look(t.name, f, t.mime.startsWith("image/"), g[0] + (g[1].isEmpty() ? "" : "\n" + g[1]), Brief.got(Basket.this, t.id)); } });
        act(b, "✕", "Take out " + t.name, new View.OnClickListener() { public void onClick(View v) { new android.app.AlertDialog.Builder(Basket.this).setTitle("Take it out of the basket?").setMessage("Only this copy goes. The original on the phone stays.").setNegativeButton("No", null).setPositiveButton("Take it out", new android.content.DialogInterface.OnClickListener() { public void onClick(android.content.DialogInterface d, int n) { Tray.remove(Basket.this, t.id, true); draw(); } }).show(); } }); c.addView(b);
    }
    /** For MY TOOL, only if he wants: its kind and a note. */
    private void more(final Tray.T t) { final LinearLayout v = new LinearLayout(this); v.setOrientation(LinearLayout.VERTICAL); v.setPadding(dp(18), dp(8), dp(18), 0); final android.widget.Spinner k = new android.widget.Spinner(this); k.setAdapter(new android.widget.ArrayAdapter<String>(this, android.R.layout.simple_spinner_dropdown_item, MyTool.KINDS)); final String now = Tray.kind(this, t); for (int i = 0; i < MyTool.KINDS.length; i++) if (MyTool.KINDS[i].equals(now)) k.setSelection(i); v.addView(k, new LinearLayout.LayoutParams(-1, dp(50))); final android.widget.EditText e = new android.widget.EditText(this); e.setHint("Note (only if you want)"); e.setText(t.note); v.addView(e);
        new android.app.AlertDialog.Builder(this).setTitle("What is it?").setView(v).setNegativeButton("Cancel", null).setPositiveButton("OK", new android.content.DialogInterface.OnClickListener() { public void onClick(android.content.DialogInterface d, int n) { String s = MyTool.KINDS[k.getSelectedItemPosition()]; t.kind = s.equals(now) && t.kind.isEmpty() ? "" : s; String x = e.getText().toString().replaceAll("\\s+", " ").trim(); t.note = x.length() > 160 ? x.substring(0, 160) : x; Tray.put(Basket.this, t); draw(); } }).show(); }

    /** New files anywhere on the phone, each with one press "+ Take". */
    private void news(boolean two) {
        final List<Papers.P> ps = Papers.waiting(this); Set<String> keep = new HashSet<String>(); for (Papers.P p : Papers.all(this)) keep.add(p.id()); for (Tray.T t : Tray.all(this)) keep.add(t.id); Brief.tidy(this, keep);
        int q = Papers.queued(this).size(); if (q > 0) text("⏳ " + q + (q == 1 ? " paper goes by itself" : " papers go by themselves") + " as soon as there is internet.", 15, "#0F766E", true);
        if (!Papers.on(this)) { btn("New files on this phone: switched off – switch on", false, new View.OnClickListener() { public void onClick(View v) { getSharedPreferences("mo", 0).edit().putBoolean("papers", true).apply(); Papers.scan(Basket.this); draw(); } }); return; }
        if (!Papers.readable(this)) text("The phone's folders cannot be read yet: ⚙ › 5 \"Allow files\".", 15, "#B7791F", false);
        btn("New on this phone · " + ps.size() + (showNew ? "  ▴" : "  ▾"), false, new View.OnClickListener() { public void onClick(View v) { showNew = !showNew; draw(); } }); if (!showNew) return;
        final List<Papers.P> show = ps.size() > 40 ? new ArrayList<Papers.P>(ps.subList(0, 40)) : ps; for (Papers.P p : show) fresh(p); if (ps.size() > 40) text("… and " + (ps.size() - 40) + " more – they come up when these are done.", 14, "#52606D", false);
        for (final String id : new ArrayList<String>(gone.keySet())) { LinearLayout r = new LinearLayout(this); r.setGravity(android.view.Gravity.CENTER_VERTICAL); TextView t = new TextView(this); t.setText("“" + gone.get(id) + "” – not business, off the list"); t.setTextSize(13); t.setTextColor(Color.parseColor("#52606D")); r.addView(t, new LinearLayout.LayoutParams(0, -2, 1)); Button u = small("↩ Put it back", "#0F766E"); u.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { gone.remove(id); Papers.mark(Basket.this, id, 'W'); draw(); Agent.papers(Basket.this); } }); r.addView(u); l.addView(r); }
    }
    private void fresh(final Papers.P p) {
        final String id = p.id(); final java.io.File f = new java.io.File(p.path); Brief.want(this, id, f, p.name()); final String[] g = Brief.got(this, id); boolean said = g != null && !g[0].isEmpty(); LinearLayout c = box(false), r = new LinearLayout(this), w = new LinearLayout(this), back = l; w.setOrientation(LinearLayout.VERTICAL); l = w;
        text(said ? g[0] : p.name(), 16, "#1F2933", true).setMaxLines(3); if (g != null && !g[1].isEmpty()) text(g[1], 14, "#0F766E", true).setMaxLines(3); else if (g == null && Brief.can(p.name(), p.size)) text("Reading it…", 13, "#52606D", false);
        text((said ? p.name() + "\n" : "") + new SimpleDateFormat("d MMM HH:mm", Locale.ENGLISH).format(new Date(p.at)) + " · " + Papers.place(p.path) + " · " + Brief.ext(p.name()).toUpperCase(), 12, "#52606D", false).setMaxLines(3); l = back; r.addView(w, new LinearLayout.LayoutParams(0, -2, 1)); if (p.name().toLowerCase().endsWith(".pdf")) r.addView(thumb(id, f, false), new LinearLayout.LayoutParams(dp(54), dp(74))); c.addView(r);
        LinearLayout b = new LinearLayout(this); b.setGravity(android.view.Gravity.END | android.view.Gravity.CENTER_VERTICAL); act(b, "✕ Not business", "Not business: " + p.name(), new View.OnClickListener() { public void onClick(View v) { gone.put(id, p.name()); Papers.mark(Basket.this, id, 'N'); draw(); Agent.papers(Basket.this); } }); act(b, "👁 Look", "Look at " + p.name(), new View.OnClickListener() { public void onClick(View v) { look(p.name(), f, false, said(g), g); } });
        final Button k = small("+ Take", "#FFFFFF"); k.setBackgroundColor(Color.parseColor("#0F766E")); k.setContentDescription("Take " + p.name()); k.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { k.setEnabled(false); Tray.take(Basket.this, android.net.Uri.fromFile(f), p.name(), Papers.mime(p.name()), Papers.place(p.path), id, new Runnable() { public void run() { boolean in = false; for (Tray.T t : Tray.all(Basket.this)) in |= id.equals(t.src); if (in || !f.exists()) Papers.mark(Basket.this, id, 'S'); if (seen) draw(); Agent.papers(Basket.this); } }); } }); b.addView(k); c.addView(b); }
    private static String said(String[] g) { return g == null ? "" : g[0] + (g[1].isEmpty() ? "" : "\n" + g[1]); }

    /** What he held or photographed today and did not take. */
    private void lately() { final List<Agent.Got> gs = Agent.seen(); if (gs.isEmpty()) return; btn("Seen today, not taken · " + gs.size() + (showSeen ? "  ▴" : "  ▾"), false, new View.OnClickListener() { public void onClick(View v) { showSeen = !showSeen; draw(); } }); if (!showSeen) return;
        for (final Agent.Got g : gs) { LinearLayout r = new LinearLayout(this); r.setGravity(android.view.Gravity.CENTER_VERTICAL); TextView t = new TextView(this); t.setText(g.text + (g.app == null ? "" : "\n" + Look.app(this, g.app))); t.setTextSize(14); t.setTextColor(Color.parseColor("#1F2933")); r.addView(t, new LinearLayout.LayoutParams(0, -2, 1)); Button k = small("+ Take", "#0F766E"); k.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { Agent.take(g); } }); r.addView(k); l.addView(r); } }

    /** Always in sight: where to → sure → 10 seconds with Undo. */
    private void foot(final List<Tray.T> ts, final int go, boolean two) {
        LinearLayout list = l; l = foot; final List<String> hold = new ArrayList<String>(); for (Out.I i : Out.all(this)) if (i.due > 0 && i.open()) hold.add(i.id);
        if (!hold.isEmpty()) { clock = text(secs(), 18, "#0F766E", true); clock.setImportantForAccessibility(View.IMPORTANT_FOR_ACCESSIBILITY_NO); btn("↩ Undo – do not send", true, new View.OnClickListener() { public void onClick(View v) { for (String id : hold) Out.undo(Basket.this, id); Agent.papers(Basket.this); draw(); } }); }
        if (go > 0 && dest == 0) { text("Send " + go + (go == 1 ? " thing to:" : " things to:"), 15, "#1F2933", true); int same = -1; for (Tray.T t : ts) if (!t.off) { int d = Out.dest(this, t.name, t.path.isEmpty() ? t.text : Brief.kind(this, t.id)); same = same < 0 || same == d ? d : 0; } SendTo.three(l, 0, Math.max(0, same), two, new SendTo.Pick() { public void pick(int d) { dest = d; draw(); } }); }
        else if (go > 0) { text("Sure? " + go + (go == 1 ? " thing" : " things") + " to " + Out.to(dest) + ".", 17, "#1F2933", true); LinearLayout r = new LinearLayout(this); l = r; Button yes = btn("Yes, send", true, new View.OnClickListener() { public void onClick(View v) { int d = dest; dest = 0; for (Tray.T t : ts) if (!t.off) Tray.send(Basket.this, t.id, d, Tray.kind(Basket.this, t)); draw(); } }), no = btn("No", false, new View.OnClickListener() { public void onClick(View v) { dest = 0; draw(); } }); yes.setLayoutParams(new LinearLayout.LayoutParams(0, -2, 2)); no.setLayoutParams(new LinearLayout.LayoutParams(0, -2, 1)); foot.addView(r); }
        l = list; foot.setVisibility(foot.getChildCount() > 0 ? View.VISIBLE : View.GONE); }

    /** Three steps in plain words – the first time, and behind the "?". */
    private void guide() { LinearLayout v = new LinearLayout(this); v.setOrientation(LinearLayout.VERTICAL); v.setPadding(dp(20), dp(8), dp(20), 0); String[][] g = { { "1. Take", "In any app hold down a message, a number or a file, or take a screenshot. A small sign stands on the round logo – tap it once. ✓ In the basket. Go on with what you were doing." }, { "2. Look", "Tap the logo when no sign is on it: here lies everything you took, and what is new on this phone. Take the tick off what should wait." }, { "3. Send", "Press MoreOrderz, MY TOOL or Both, then Yes. For 10 seconds there is Undo; later “What I sent” › Take it back." }, { "Other ways", "Share › “MoreOrderz basket” in any app, for one or many files. Hold the logo down for the old menu." } };
        for (String[] x : g) { SendTo.text(v, x[0], 17, "#0F766E", true); SendTo.text(v, x[1], 15, "#1F2933", false); } ScrollView sc = new ScrollView(this); sc.addView(v); new android.app.AlertDialog.Builder(this).setTitle("How it works").setView(sc).setPositiveButton("OK", null).show(); }

    /* small pictures of the first page, made once, off the main thread */
    private static final android.util.LruCache<String, android.graphics.Bitmap> THUMBS = new android.util.LruCache<String, android.graphics.Bitmap>(80); private static final java.util.concurrent.ExecutorService POOL = java.util.concurrent.Executors.newSingleThreadExecutor(); private static final Set<String> NONE = java.util.Collections.synchronizedSet(new HashSet<String>());
    private View thumb(final String id, final java.io.File f, final boolean img) { final android.widget.ImageView v = new android.widget.ImageView(this); v.setScaleType(android.widget.ImageView.ScaleType.FIT_CENTER); v.setPadding(dp(1), dp(1), dp(1), dp(1)); final android.graphics.Bitmap b = THUMBS.get(id); if (b != null) { v.setBackgroundColor(Color.parseColor("#CBD5D1")); v.setImageBitmap(b); return v; } if (NONE.contains(id)) return v; final int wd = dp(54);
        POOL.execute(new Runnable() { public void run() { android.graphics.Bitmap m = THUMBS.get(id); if (m == null && !NONE.contains(id)) m = img ? small(f, wd) : Brief.page(f, wd); if (m == null) { NONE.add(id); return; } THUMBS.put(id, m); final android.graphics.Bitmap k = m; h.post(new Runnable() { public void run() { v.setBackgroundColor(Color.parseColor("#CBD5D1")); v.setImageBitmap(k); } }); } }); return v; }
    private static android.graphics.Bitmap small(java.io.File f, int w) { try { android.graphics.BitmapFactory.Options o = new android.graphics.BitmapFactory.Options(); o.inJustDecodeBounds = true; android.graphics.BitmapFactory.decodeFile(f.getPath(), o); o.inSampleSize = Math.max(1, o.outWidth / Math.max(1, w)); o.inJustDecodeBounds = false; return android.graphics.BitmapFactory.decodeFile(f.getPath(), o); } catch (Throwable e) { return null; } }
    /** A bigger look: the picture, the first page, or the first lines of a sheet. */
    private void look(String name, final java.io.File f, final boolean img, String head, String[] g) {
        final LinearLayout v = new LinearLayout(this); v.setOrientation(LinearLayout.VERTICAL); v.setPadding(dp(14), dp(8), dp(14), dp(8)); ScrollView sc = new ScrollView(this); sc.addView(v); final String words = g == null ? "" : g[2]; final boolean pdf = name.toLowerCase().endsWith(".pdf");
        if (!head.isEmpty()) SendTo.text(v, head, 15, "#0F766E", true); final TextView t = SendTo.text(v, pdf || img ? "One moment…" : words.isEmpty() ? "Nothing can be shown of this file here." : words, 13, "#1F2933", false);
        new android.app.AlertDialog.Builder(this).setTitle(name).setView(sc).setPositiveButton("Close", null).show(); if (!pdf && !img) return; final int wd = Math.min(1100, getResources().getDisplayMetrics().widthPixels);
        POOL.execute(new Runnable() { public void run() { final android.graphics.Bitmap b = img ? small(f, wd) : Brief.page(f, wd); h.post(new Runnable() { public void run() { if (isFinishing()) return; t.setText(b != null ? img ? "" : "The first page:" : words.isEmpty() ? "It cannot be opened here (a PDF may have a password)." : words); if (b != null) { android.widget.ImageView i = new android.widget.ImageView(Basket.this); i.setAdjustViewBounds(true); i.setImageBitmap(b); v.addView(i, new LinearLayout.LayoutParams(-1, -2)); } } }); } });
    }
    private Button small(String t, String col) { Button b = new Button(this); b.setText(t); b.setAllCaps(false); b.setTextSize(13); b.setTextColor(Color.parseColor(col)); b.setMinHeight(dp(44)); b.setMinimumHeight(dp(44)); return b; }

    /** What is on its way (Undo while the 10 seconds run) on top; what arrived folded below, each with Take it back. */
    private boolean sent(boolean top) {
        List<Out.I> a = Out.all(this), s = new ArrayList<Out.I>(); for (int i = a.size() - 1; i >= 0; i--) if ((a.get(i).open() || a.get(i).mo.equals("E") || a.get(i).mt.equals("E")) == top) s.add(a.get(i)); if (s.isEmpty()) return false;
        if (top) { for (Out.I i : s) if (i.due == 0) row(i); boolean mv = false; for (Out.I i : s) mv |= i.open(); return mv; }
        btn("What I sent · " + s.size() + (showSent ? "  ▴" : "  ▾"), false, new View.OnClickListener() { public void onClick(View v) { showSent = !showSent; draw(); } }); if (showSent) for (int k = 0; k < Math.min(40, s.size()); k++) row(s.get(k)); return false;
    }
    private void row(final Out.I i) { String[] g = i.src.isEmpty() ? null : Brief.got(this, i.src); if (g != null && !g[0].isEmpty()) text(g[0] + (g[1].isEmpty() ? "" : " · " + g[1]), 14, "#0F766E", true).setMaxLines(3); text(i.text.isEmpty() ? i.name : "“" + (i.text.length() > 60 ? i.text.substring(0, 60) + "…" : i.text) + "”", 15, "#1F2933", true); text(SendTo.status(i), 14, "#52606D", false); LinearLayout r = new LinearLayout(this);
        if (i.mo.equals("E") || i.mt.equals("E")) { Button b = small("Try again", "#0F766E"); b.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { Out.again(Basket.this, i.id); draw(); } }); r.addView(b); }
        if (i.arrived() || i.open()) { Button b = small("↩ Take it back", "#1F2933"); b.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { List<String> x = new ArrayList<String>(); x.add(i.id); SendTo.back(Basket.this, x, new Runnable() { public void run() { draw(); } }); } }); r.addView(b); }
        else { Button b = small("Take it off this list", "#1F2933"); b.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { Out.forget(Basket.this, i.id); Agent.papers(Basket.this); } }); r.addView(b); } l.addView(r); }
}

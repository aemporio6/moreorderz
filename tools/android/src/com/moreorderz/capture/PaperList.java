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

/** The list on the phone (owner 24-12 18:17): new papers of WhatsApp Business. Tick → Send → they stand in Capture › To place. "Not business" takes a paper off the list. */
public class PaperList extends Activity {
    private LinearLayout l, foot; private ScrollView s; private final Handler h = new Handler();
    private int dp(int v) { return (int) (v * getResources().getDisplayMetrics().density + 0.5f); }

    @Override protected void onCreate(Bundle b) { super.onCreate(b); prefer = Agent.want();
        LinearLayout page = new LinearLayout(this); page.setOrientation(LinearLayout.VERTICAL); page.setBackgroundColor(Color.WHITE); l = new LinearLayout(this); l.setOrientation(LinearLayout.VERTICAL); l.setPadding(dp(14), dp(16), dp(14), dp(20)); s = new ScrollView(this); s.addView(l); page.addView(s, new LinearLayout.LayoutParams(-1, 0, 1));
        foot = new LinearLayout(this); foot.setOrientation(LinearLayout.VERTICAL); foot.setPadding(dp(14), dp(6), dp(14), dp(10)); foot.setBackgroundColor(Color.parseColor("#EEF6F4")); page.addView(foot, new LinearLayout.LayoutParams(-1, -2)); setContentView(page); }
    @Override protected void onResume() { super.onResume(); seen = true; Agent.cover(PaperList.this, true); Out.watch.add(tick); Brief.watch.add(read); Papers.scan(this); Out.soon(this, 0); draw(); Agent.papers(this); }

    @Override protected void onPause() { seen = false; Out.watch.remove(tick); Brief.watch.remove(read); h.removeCallbacks(tick); h.removeCallbacks(later); Agent.cover(PaperList.this, false); super.onPause(); }
    /* one paper was read: its line comes in – at most twice a second, so the list does not jump */
    private final Runnable later = new Runnable() { public void run() { if (seen && !isFinishing()) draw(); } }, read = new Runnable() { public void run() { h.removeCallbacks(later); h.postDelayed(later, 500); } };
    private TextView text(String t, int size, String col, boolean bold) { TextView v = new TextView(this); v.setText(t); v.setTextSize(size); v.setTextColor(Color.parseColor(col)); v.getPaint().setFakeBoldText(bold); v.setPadding(0, dp(4), 0, dp(4)); l.addView(v); return v; }
    private Button btn(String t, boolean main, View.OnClickListener on) { Button b = new Button(this); b.setText(t); b.setAllCaps(false); b.setTextSize(16); b.setOnClickListener(on); if (main) { b.setTextColor(Color.WHITE); b.setBackgroundColor(Color.parseColor("#0F766E")); }
        LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT); p.topMargin = dp(10); l.addView(b, p); return b; }

    private int all, prefer;      // all: chosen on top of the list, for papers without a choice of their own · prefer: pressed in the menu – only shown as the suggestion
    private final java.util.Map<String, Integer> dest = new java.util.HashMap<String, Integer>(); private final java.util.LinkedHashMap<String, String> gone = new java.util.LinkedHashMap<String, String>(); private boolean asked, showSent, seen; private final Runnable tick = new Runnable() { public void run() { if (isFinishing() || !seen) return; if (clock != null && sig().equals(sig)) { clock.setText(secs()); h.removeCallbacks(this); h.postDelayed(this, 1000); } else if (clock == null && sig().equals(sig)) h.postDelayed(this, 3000); else draw(); } };
    private TextView clock; private String sig = ""; private String sig() { StringBuilder b = new StringBuilder(); for (Out.I i : Out.all(this)) b.append(i.id).append(i.due > 0).append(SendTo.status(i)); return b.append(Papers.waiting(this).size()).toString(); }      // built anew only when something changed
    private String secs() { long left = 0; int n = 0; for (Out.I i : Out.all(this)) if (i.due > 0 && i.open()) { n++; left = Math.max(left, i.due - System.currentTimeMillis()); } return n + (n == 1 ? " goes in " : " go in ") + (Math.max(0, left) + 999) / 1000 + " seconds"; }
    /** Where he sends it: 0 = it stays here. Nothing is chosen for him – a wrong paper must not go because he did not look. */
    private int to(Papers.P p) { Integer d = dest.get(p.id()); return d == null ? all : d; }

    private void draw() {
        h.removeCallbacks(tick); final int y = s.getScrollY(); s.post(new Runnable() { public void run() { s.scrollTo(0, y); } }); clock = null; sig = sig(); l.removeAllViews(); foot.removeAllViews();      // the list stays where he was reading
        final List<Papers.P> ps = Papers.waiting(this); final boolean two = MyTool.open(this); if (!two && all > 1) all = 0; text("Papers from WhatsApp Business", 21, "#0F766E", true);
        if (!Door.open(this)) { text("This phone is not connected to MoreOrderz yet. Press the button, sign in once in the small window, then come back.", 15, "#B7791F", false); btn("Connect this phone", true, new View.OnClickListener() { public void onClick(View v) { startActivity(new Intent(PaperList.this, Go.class).setAction(Go.CONNECT)); } }); }
        boolean moving = sent(true);
        if (!Papers.on(this)) { text("Looking for papers is switched off.", 15, "#52606D", false); btn("Switch it on", true, new View.OnClickListener() { public void onClick(View v) { getSharedPreferences("mo", 0).edit().putBoolean("papers", true).apply(); Papers.scan(PaperList.this); draw(); } }); }
        else if (!Papers.readable(this)) text("The WhatsApp Business folder cannot be read. In the MoreOrderz agent press 5 \"Allow files\". In WhatsApp Business: Settings › Storage and data › Media auto-download › Documents.", 15, "#B7791F", false);
        text(ps.isEmpty() ? "Nothing new. A PDF, Excel, Word or CSV that comes in WhatsApp Business will stand here by itself." : "Nothing has left the phone yet. Press where a paper should go; press it again and it stays. Then Send, below.", 14, "#52606D", false);
        int q = Papers.queued(this).size(); if (q > 0) text("⏳ " + q + (q == 1 ? " paper goes by itself" : " papers go by themselves") + " as soon as there is internet.", 15, "#0F766E", true);
        final List<Papers.P> show = ps.size() > 60 ? new ArrayList<Papers.P>(ps.subList(0, 60)) : ps; Set<String> keep = new HashSet<String>(); for (Papers.P p : Papers.all(this)) keep.add(p.id()); Brief.tidy(this, keep);
        if (show.size() > 1) { int same = to(show.get(0)); for (Papers.P p : show) if (to(p) != same) same = 0; final int now = same; text("All " + show.size() + " of them:", 14, "#52606D", true); SendTo.three(l, now, 0, two, new SendTo.Pick() { public void pick(int d) { all = d == now ? 0 : d; dest.clear(); asked = false; draw(); } }); }
        for (final Papers.P p : show) card(p, two);
        if (ps.size() > show.size()) text("… and " + (ps.size() - show.size()) + " more – they come up when these are done.", 14, "#52606D", false);
        for (final String id : new ArrayList<String>(gone.keySet())) { LinearLayout r = new LinearLayout(this); r.setGravity(android.view.Gravity.CENTER_VERTICAL); TextView t = new TextView(this); t.setText("“" + gone.get(id) + "” – not business, off the list"); t.setTextSize(13); t.setTextColor(Color.parseColor("#52606D")); r.addView(t, new LinearLayout.LayoutParams(0, -2, 1)); Button u = small("↩ Put it back", "#0F766E"); u.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { gone.remove(id); Papers.mark(PaperList.this, id, 'W'); draw(); Agent.papers(PaperList.this); } }); r.addView(u); l.addView(r); }
        final List<Papers.P> go = new ArrayList<Papers.P>(); int[] n = new int[4]; for (Papers.P p : show) if (to(p) > 0) { go.add(p); n[to(p)]++; }
        LinearLayout list = l; l = foot;
        final List<String> hold = new ArrayList<String>(); for (Out.I i : Out.all(this)) if (i.due > 0 && i.open()) hold.add(i.id);
        if (!hold.isEmpty()) { clock = text(secs(), 18, "#0F766E", true); clock.setImportantForAccessibility(View.IMPORTANT_FOR_ACCESSIBILITY_NO); btn("↩ Undo – do not send", true, new View.OnClickListener() { public void onClick(View v) { for (String id : hold) Out.undo(PaperList.this, id); Agent.papers(PaperList.this); draw(); } }); }
        if (busy) text("Taking the papers…", 16, "#0F766E", true);
        else if (!go.isEmpty() && !asked) { Button b = btn("Send " + go.size(), true, new View.OnClickListener() { public void onClick(View v) { asked = true; draw(); } }); b.setEnabled(two || Door.open(this)); }
        else if (!go.isEmpty()) { StringBuilder s = new StringBuilder("Sure? "); if (n[3] > 0) s.append(n[3]).append(" to both tools"); if (n[1] > 0) s.append(n[3] > 0 ? ", " : "").append(n[1]).append(" to MoreOrderz"); if (n[2] > 0) s.append(n[3] + n[1] > 0 ? ", " : "").append(n[2]).append(" to MY TOOL"); text(s + ".", 17, "#1F2933", true);
            LinearLayout r = new LinearLayout(this); l = r; Button yes = btn("Yes, send", true, new View.OnClickListener() { public void onClick(View v) { send(go); } }), no = btn("No", false, new View.OnClickListener() { public void onClick(View v) { asked = false; draw(); } }); yes.setLayoutParams(new LinearLayout.LayoutParams(0, -2, 2)); no.setLayoutParams(new LinearLayout.LayoutParams(0, -2, 1)); foot.addView(r); }
        l = list; foot.setVisibility(foot.getChildCount() > 0 ? View.VISIBLE : View.GONE);
        if (!moving) sent(false);
        btn("Close", false, new View.OnClickListener() { public void onClick(View v) { finish(); } }); if (moving) h.postDelayed(tick, 1000);
    }

    /** One paper: what it is (read on the phone), amount · cartons · pieces, its file name, and where it goes. */
    private void card(final Papers.P p, boolean two) {
        final String id = p.id(); final java.io.File f = new java.io.File(p.path); Brief.want(this, id, f, p.name()); final String[] g = Brief.got(this, id); final int d = to(p); String read = Brief.kind(this, id);
        LinearLayout c = new LinearLayout(this); c.setOrientation(LinearLayout.VERTICAL); c.setPadding(dp(10), dp(8), dp(10), dp(8)); android.graphics.drawable.GradientDrawable bg = new android.graphics.drawable.GradientDrawable(); bg.setCornerRadius(dp(14)); bg.setColor(Color.parseColor(d > 0 ? "#EEF6F4" : "#FFFFFF")); bg.setStroke(dp(d > 0 ? 2 : 1), Color.parseColor(d > 0 ? "#0F766E" : "#CBD5D1")); c.setBackground(bg); LinearLayout.LayoutParams cp = new LinearLayout.LayoutParams(-1, -2); cp.topMargin = dp(10); l.addView(c, cp);
        LinearLayout r = new LinearLayout(this), w = new LinearLayout(this); w.setOrientation(LinearLayout.VERTICAL); LinearLayout back = l; l = w; boolean said = g != null && !g[0].isEmpty();
        if (said) text(g[0], 16, "#1F2933", true).setMaxLines(3); else text(p.name(), 16, "#1F2933", true).setMaxLines(3);
        if (g != null && !g[1].isEmpty()) text(g[1], 14, "#0F766E", true).setMaxLines(3); else if (g == null && Brief.can(p.name(), p.size)) text("Reading it…", 13, "#52606D", false);
        text((said ? p.name() + "\n" : "") + new SimpleDateFormat("d MMM HH:mm", Locale.ENGLISH).format(new Date(p.at)) + " · " + Brief.ext(p.name()).toUpperCase() + " · " + (p.size > 1048576 ? (p.size / 1048576) + " MB" : Math.max(1, p.size / 1024) + " KB"), 12, "#52606D", false).setMaxLines(3); l = c;
        r.addView(w, new LinearLayout.LayoutParams(0, -2, 1)); if (p.name().toLowerCase().endsWith(".pdf")) r.addView(thumb(id, f), new LinearLayout.LayoutParams(dp(54), dp(74))); c.addView(r);
        View.OnClickListener look = new View.OnClickListener() { public void onClick(View v) { look(p, g); } }; r.setOnClickListener(look);
        SendTo.three(c, d, d > 0 ? 0 : prefer > 0 && two ? prefer : Out.dest(this, p.name(), read), two, new SendTo.Pick() { public void pick(int k) { dest.put(id, d == k ? 0 : k); asked = false; draw(); } });
        LinearLayout b = new LinearLayout(this); b.setGravity(android.view.Gravity.END); Button see = small("👁 Look", "#52606D"), n = small("✕ Not business", "#52606D"); see.setOnClickListener(look); n.setContentDescription("Not business: " + p.name()); n.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { gone.put(id, p.name()); dest.remove(id); Papers.mark(PaperList.this, id, 'N'); draw(); Agent.papers(PaperList.this); } });
        for (Button x : new Button[] { see, n }) { x.setBackgroundColor(Color.TRANSPARENT); b.addView(x); } c.addView(b); l = back;
    }
    /* small pictures of the first page, made once, off the main thread */
    private static final android.util.LruCache<String, android.graphics.Bitmap> THUMBS = new android.util.LruCache<String, android.graphics.Bitmap>(80); private static final java.util.concurrent.ExecutorService POOL = java.util.concurrent.Executors.newSingleThreadExecutor(); private static final Set<String> NONE = java.util.Collections.synchronizedSet(new HashSet<String>());
    private View thumb(final String id, final java.io.File f) { final android.widget.ImageView v = new android.widget.ImageView(this); v.setScaleType(android.widget.ImageView.ScaleType.FIT_CENTER); v.setPadding(dp(1), dp(1), dp(1), dp(1)); final android.graphics.Bitmap b = THUMBS.get(id); if (b != null) { v.setBackgroundColor(Color.parseColor("#CBD5D1")); v.setImageBitmap(b); return v; } if (NONE.contains(id)) return v; final int wd = dp(54);
        POOL.execute(new Runnable() { public void run() { android.graphics.Bitmap m = THUMBS.get(id); if (m == null && !NONE.contains(id)) m = Brief.page(f, wd); if (m == null) { NONE.add(id); return; } THUMBS.put(id, m); final android.graphics.Bitmap k = m; h.post(new Runnable() { public void run() { v.setBackgroundColor(Color.parseColor("#CBD5D1")); v.setImageBitmap(k); } }); } }); return v; }
    /** A bigger look: the first page, or the first lines of a sheet. */
    private void look(final Papers.P p, final String[] g) {
        final LinearLayout v = new LinearLayout(this); v.setOrientation(LinearLayout.VERTICAL); v.setPadding(dp(14), dp(8), dp(14), dp(8)); ScrollView sc = new ScrollView(this); sc.addView(v); final String words = g == null ? "" : g[2]; final boolean pdf = p.name().toLowerCase().endsWith(".pdf");
        if (g != null && !g[0].isEmpty()) SendTo.text(v, g[0] + (g[1].isEmpty() ? "" : "\n" + g[1]), 15, "#0F766E", true); final TextView t = SendTo.text(v, pdf ? "One moment…" : words.isEmpty() ? "Nothing can be shown of this file here." : words, 13, "#1F2933", false);
        new android.app.AlertDialog.Builder(this).setTitle(p.name()).setView(sc).setPositiveButton("Close", null).show(); if (!pdf) return;
        POOL.execute(new Runnable() { public void run() { final android.graphics.Bitmap b = Brief.page(new java.io.File(p.path), Math.min(1100, getResources().getDisplayMetrics().widthPixels)); h.post(new Runnable() { public void run() { if (isFinishing()) return; t.setText(b != null ? "The first page:" : words.isEmpty() ? "This PDF cannot be opened here (it may have a password)." : words); if (b != null) { android.widget.ImageView i = new android.widget.ImageView(PaperList.this); i.setAdjustViewBounds(true); i.setImageBitmap(b); v.addView(i, new LinearLayout.LayoutParams(-1, -2)); } } }); } });
    }
    private Button small(String t, String col) { Button b = new Button(this); b.setText(t); b.setAllCaps(false); b.setTextSize(13); b.setTextColor(Color.parseColor(col)); b.setMinHeight(dp(44)); b.setMinimumHeight(dp(44)); return b; }

    /** What is on its way (Undo while the 10 seconds run) on top; what arrived folded below, each with Take it back. */
    private boolean sent(boolean top) {
        List<Out.I> a = Out.all(this), s = new ArrayList<Out.I>(); for (int i = a.size() - 1; i >= 0; i--) if ((a.get(i).open() || a.get(i).mo.equals("E") || a.get(i).mt.equals("E")) == top) s.add(a.get(i)); if (s.isEmpty()) return false;
        if (top) { for (Out.I i : s) if (i.due == 0) row(i); boolean mv = false; for (Out.I i : s) mv |= i.open(); return mv; }
        btn("What I sent · " + s.size() + (showSent ? "  ▴" : "  ▾"), false, new View.OnClickListener() { public void onClick(View v) { showSent = !showSent; draw(); } }); if (showSent) for (int k = 0; k < Math.min(40, s.size()); k++) row(s.get(k)); return false;
    }
    private void row(final Out.I i) { String[] g = i.src.isEmpty() ? null : Brief.got(this, i.src); if (g != null && !g[0].isEmpty()) text(g[0] + (g[1].isEmpty() ? "" : " · " + g[1]), 14, "#0F766E", true).setMaxLines(3); text(i.text.isEmpty() ? i.name : "“" + (i.text.length() > 60 ? i.text.substring(0, 60) + "…" : i.text) + "”", 15, "#1F2933", true); text(SendTo.status(i), 14, "#52606D", false); LinearLayout r = new LinearLayout(this);
        if (i.mo.equals("E") || i.mt.equals("E")) { Button b = small("Try again", "#0F766E"); b.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { Out.again(PaperList.this, i.id); draw(); } }); r.addView(b); }
        if (i.arrived() || i.open()) { Button b = small("↩ Take it back", "#1F2933"); b.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { List<String> x = new ArrayList<String>(); x.add(i.id); SendTo.back(PaperList.this, x, new Runnable() { public void run() { draw(); } }); } }); r.addView(b); }
        else { Button b = small("Take it off this list", "#1F2933"); b.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { Out.forget(PaperList.this, i.id); Agent.papers(PaperList.this); } }); r.addView(b); } l.addView(r); }

    private void send(final List<Papers.P> go) {
        if (busy) return; busy = true; asked = false; final java.util.Map<String, Integer> where = new java.util.HashMap<String, Integer>(); for (Papers.P p : go) where.put(p.id(), to(p)); all = 0; dest.clear(); draw();
        new Thread(new Runnable() { public void run() { final int bad = pack(go, where); h.post(new Runnable() { public void run() { busy = false; if (bad > 0) android.widget.Toast.makeText(getApplicationContext(), bad + " could not be read from the phone – still in the list", android.widget.Toast.LENGTH_LONG).show(); Agent.papers(PaperList.this); if (seen) draw(); } }); } }).start();
    }
    private volatile boolean busy;
    /** Each gets its own copy first, then it counts as taken – never the other way round. */
    private int pack(List<Papers.P> go, java.util.Map<String, Integer> where) {
        int bad = 0; for (Papers.P p : go) try { java.io.File f = Out.copy(this, new java.io.FileInputStream(p.path), p.name()); int d = where.get(p.id()); Out.add(this, f, p.name(), Papers.mime(p.name()), "", d, MyTool.KINDS[Out.kind(p.name(), Brief.kind(this, p.id()))], "", "", p.id()); Papers.mark(this, p.id(), 'S'); } catch (Exception e) { bad++; Log.e(this, "paper_send", false, e.getClass().getSimpleName()); }
        return bad;
    }
}

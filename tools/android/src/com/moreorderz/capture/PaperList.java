package com.moreorderz.capture;

import android.app.Activity;
import android.content.Intent;
import android.graphics.Color;
import android.os.Bundle;
import android.os.Handler;
import android.view.View;
import android.widget.Button;
import android.widget.CheckBox;
import android.widget.CompoundButton;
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
    private LinearLayout l; private ScrollView s; private final Set<String> off = new HashSet<String>(); private final Handler h = new Handler();
    private int dp(int v) { return (int) (v * getResources().getDisplayMetrics().density + 0.5f); }

    @Override protected void onCreate(Bundle b) { super.onCreate(b); l = new LinearLayout(this); l.setOrientation(LinearLayout.VERTICAL); l.setPadding(dp(16), dp(20), dp(16), dp(28)); l.setBackgroundColor(Color.WHITE); s = new ScrollView(this); s.setBackgroundColor(Color.WHITE); s.addView(l); setContentView(s); }
    @Override protected void onResume() { super.onResume(); seen = true; Agent.cover(PaperList.this, true); Out.watch.add(tick); Papers.scan(this); Out.soon(this, 0); draw(); Agent.papers(this); }

    @Override protected void onPause() { seen = false; Out.watch.remove(tick); h.removeCallbacks(tick); Agent.cover(PaperList.this, false); super.onPause(); }
    private TextView text(String t, int size, String col, boolean bold) { TextView v = new TextView(this); v.setText(t); v.setTextSize(size); v.setTextColor(Color.parseColor(col)); v.getPaint().setFakeBoldText(bold); v.setPadding(0, dp(4), 0, dp(4)); l.addView(v); return v; }
    private Button btn(String t, boolean main, View.OnClickListener on) { Button b = new Button(this); b.setText(t); b.setAllCaps(false); b.setTextSize(16); b.setOnClickListener(on); if (main) { b.setTextColor(Color.WHITE); b.setBackgroundColor(Color.parseColor("#0F766E")); }
        LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT); p.topMargin = dp(10); l.addView(b, p); return b; }

    private final java.util.Map<String, Integer> dest = new java.util.HashMap<String, Integer>(); private boolean asked, showSent; private final Runnable tick = new Runnable() { public void run() { if (isFinishing() || !seen) return; if (clock != null && sig().equals(sig)) { clock.setText(secs()); h.removeCallbacks(this); h.postDelayed(this, 1000); } else if (clock == null && sig().equals(sig)) h.postDelayed(this, 3000); else draw(); } };
    private TextView clock; private String sig = ""; private String sig() { StringBuilder b = new StringBuilder(); for (Out.I i : Out.all(this)) b.append(i.id).append(i.due > 0).append(SendTo.status(i)); return b.append(Papers.waiting(this).size()).toString(); }      // built anew only when something changed
    private String secs() { long left = 0; int n = 0; for (Out.I i : Out.all(this)) if (i.due > 0 && i.open()) { n++; left = Math.max(left, i.due - System.currentTimeMillis()); } return n + (n == 1 ? " goes in " : " go in ") + (Math.max(0, left) + 999) / 1000 + " seconds"; } private boolean seen;
    private int to(Papers.P p) { Integer d = dest.get(p.id()); if (d == null) { d = Out.dest(this, p.name(), ""); dest.put(p.id(), d); } return d; }

    private void draw() {
        h.removeCallbacks(tick); final int y = s.getScrollY(); s.post(new Runnable() { public void run() { s.scrollTo(0, y); } }); clock = null; sig = sig(); l.removeAllViews();      // the list stays where he was reading
        final List<Papers.P> ps = Papers.waiting(this); final boolean two = MyTool.open(this); text("Papers from WhatsApp Business", 22, "#0F766E", true);
        if (!Door.open(this)) { text("This phone is not connected to MoreOrderz yet. Press the button, sign in once in the small window, then come back.", 15, "#B7791F", false); btn("Connect this phone", true, new View.OnClickListener() { public void onClick(View v) { startActivity(new Intent(PaperList.this, Go.class).setAction(Go.CONNECT)); } }); }
        boolean moving = sent(true); 
        if (!Papers.on(this)) { text("Looking for papers is switched off.", 15, "#52606D", false); btn("Switch it on", true, new View.OnClickListener() { public void onClick(View v) { getSharedPreferences("mo", 0).edit().putBoolean("papers", true).apply(); Papers.scan(PaperList.this); draw(); } }); }
        else if (!Papers.readable(this)) text("The WhatsApp Business folder cannot be read. In the MoreOrderz agent press 5 \"Allow files\". In WhatsApp Business: Settings › Storage and data › Media auto-download › Documents.", 15, "#B7791F", false);
        text(ps.isEmpty() ? "Nothing new. A PDF, Excel, Word or CSV that comes in WhatsApp Business will stand here by itself." : two ? "Nothing has left the phone yet. Tick what should go; the green word says where – tap it to change." : "Nothing has left the phone yet. Take the tick off what should not go, then press Send.", 15, "#52606D", false);
        int q = Papers.queued(this).size(); if (q > 0) text("⏳ " + q + (q == 1 ? " paper goes by itself" : " papers go by themselves") + " as soon as there is internet.", 15, "#0F766E", true);
        SimpleDateFormat df = new SimpleDateFormat("d MMM HH:mm", Locale.ENGLISH); final List<Papers.P> show = ps.size() > 60 ? new ArrayList<Papers.P>(ps.subList(0, 60)) : ps;
        for (final Papers.P p : show) {
            LinearLayout r = new LinearLayout(this); r.setOrientation(LinearLayout.HORIZONTAL); r.setPadding(0, dp(6), 0, dp(6)); r.setGravity(android.view.Gravity.CENTER_VERTICAL);
            CheckBox c = new CheckBox(this); c.setText(p.name() + "\n" + df.format(new Date(p.at)) + " · " + (p.size > 1048576 ? (p.size / 1048576) + " MB" : Math.max(1, p.size / 1024) + " KB")); c.setTextSize(15); c.setTextColor(Color.parseColor("#1F2933")); c.setChecked(!off.contains(p.id()));
            c.setOnCheckedChangeListener(new CompoundButton.OnCheckedChangeListener() { public void onCheckedChanged(CompoundButton b, boolean on) { if (on) off.remove(p.id()); else off.add(p.id()); asked = false; draw(); } });
            r.addView(c, new LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.WRAP_CONTENT, 1));
            LinearLayout side = new LinearLayout(this); side.setOrientation(LinearLayout.VERTICAL);
            if (two) { final Button w = small(to(p) == 3 ? "Both" : to(p) == 2 ? "MY TOOL" : "MoreOrderz", "#0F766E"); w.setContentDescription("Where " + p.name() + " goes: " + Out.to(to(p))); w.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { dest.put(p.id(), to(p) == 3 ? 1 : to(p) + 1); asked = false; draw(); } }); side.addView(w); }
            Button n = small("Not business", "#1F2933"); n.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { Papers.mark(PaperList.this, p.id(), 'N'); draw(); Agent.papers(PaperList.this); } }); side.addView(n); r.addView(side); l.addView(r);
        }
        if (ps.size() > show.size()) text("… and " + (ps.size() - show.size()) + " more – they come up when these are done.", 14, "#52606D", false);
        final List<Papers.P> go = new ArrayList<Papers.P>(); int[] n = new int[4]; for (Papers.P p : show) if (!off.contains(p.id())) { go.add(p); n[to(p)]++; }
        if (busy) text("Taking the papers…", 16, "#0F766E", true);
        if (!show.isEmpty() && !asked && !busy) { Button b = btn(go.isEmpty() ? "Tick what should go" : "Send " + go.size() + (two ? "" : " to MoreOrderz"), true, new View.OnClickListener() { public void onClick(View v) { asked = true; draw(); } }); b.setEnabled(!go.isEmpty() && (two || Door.open(this))); }
        if (!show.isEmpty() && asked && !go.isEmpty()) { StringBuilder s = new StringBuilder("Sure? "); if (n[3] > 0) s.append(n[3]).append(" to both tools"); if (n[1] > 0) s.append(n[3] > 0 ? ", " : "").append(n[1]).append(" to MoreOrderz"); if (n[2] > 0) s.append(n[3] + n[1] > 0 ? ", " : "").append(n[2]).append(" to MY TOOL"); text(s + ".", 17, "#1F2933", true);
            btn("Yes, send", true, new View.OnClickListener() { public void onClick(View v) { send(go); } }); btn("No", false, new View.OnClickListener() { public void onClick(View v) { asked = false; draw(); } }); }
        if (!moving) sent(false);
        btn("Close", false, new View.OnClickListener() { public void onClick(View v) { finish(); } }); if (moving) h.postDelayed(tick, 1000);
    }
    private Button small(String t, String col) { Button b = new Button(this); b.setText(t); b.setAllCaps(false); b.setTextSize(13); b.setTextColor(Color.parseColor(col)); b.setMinHeight(dp(44)); b.setMinimumHeight(dp(44)); return b; }

    /** What is on its way (Undo while the 10 seconds run) on top; what arrived folded below, each with Take it back. */
    private boolean sent(boolean top) {
        List<Out.I> a = Out.all(this), s = new ArrayList<Out.I>(); for (int i = a.size() - 1; i >= 0; i--) if ((a.get(i).open() || a.get(i).mo.equals("E") || a.get(i).mt.equals("E")) == top) s.add(a.get(i)); if (s.isEmpty()) return false;
        if (top) { final List<String> hold = new ArrayList<String>(); for (Out.I i : s) if (i.due > 0) hold.add(i.id);
            if (!hold.isEmpty()) { clock = text(secs(), 18, "#0F766E", true); clock.setImportantForAccessibility(View.IMPORTANT_FOR_ACCESSIBILITY_NO); btn("↩ Undo – do not send", true, new View.OnClickListener() { public void onClick(View v) { for (String id : hold) Out.undo(PaperList.this, id); Agent.papers(PaperList.this); draw(); } }); }
            for (Out.I i : s) if (i.due == 0) row(i); boolean mv = false; for (Out.I i : s) mv |= i.open(); return mv; }
        btn("What I sent · " + s.size() + (showSent ? "  ▴" : "  ▾"), false, new View.OnClickListener() { public void onClick(View v) { showSent = !showSent; draw(); } }); if (showSent) for (int k = 0; k < Math.min(40, s.size()); k++) row(s.get(k)); return false;
    }
    private void row(final Out.I i) { text(i.text.isEmpty() ? i.name : "“" + (i.text.length() > 60 ? i.text.substring(0, 60) + "…" : i.text) + "”", 15, "#1F2933", true); text(SendTo.status(i), 14, "#52606D", false); LinearLayout r = new LinearLayout(this);
        if (i.mo.equals("E") || i.mt.equals("E")) { Button b = small("Try again", "#0F766E"); b.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { Out.again(PaperList.this, i.id); draw(); } }); r.addView(b); }
        if (i.arrived() || i.open()) { Button b = small("↩ Take it back", "#1F2933"); b.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { List<String> x = new ArrayList<String>(); x.add(i.id); SendTo.back(PaperList.this, x, new Runnable() { public void run() { draw(); } }); } }); r.addView(b); }
        else { Button b = small("Take it off this list", "#1F2933"); b.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { Out.forget(PaperList.this, i.id); Agent.papers(PaperList.this); } }); r.addView(b); } l.addView(r); }

    private void send(final List<Papers.P> go) {
        if (busy) return; busy = true; asked = false; final java.util.Map<String, Integer> where = new java.util.HashMap<String, Integer>(); for (Papers.P p : go) where.put(p.id(), to(p)); draw();
        new Thread(new Runnable() { public void run() { final int bad = pack(go, where); h.post(new Runnable() { public void run() { busy = false; if (bad > 0) android.widget.Toast.makeText(getApplicationContext(), bad + " could not be read from the phone – still in the list", android.widget.Toast.LENGTH_LONG).show(); Agent.papers(PaperList.this); if (seen) draw(); } }); } }).start();
    }
    private volatile boolean busy;
    /** Each gets its own copy first, then it counts as taken – never the other way round. */
    private int pack(List<Papers.P> go, java.util.Map<String, Integer> where) {
        int bad = 0; for (Papers.P p : go) try { java.io.File f = Out.copy(this, new java.io.FileInputStream(p.path), p.name()); int d = where.get(p.id()); Out.add(this, f, p.name(), Papers.mime(p.name()), "", d, MyTool.KINDS[Out.kind(p.name())], "", "", p.id()); Papers.mark(this, p.id(), 'S'); } catch (Exception e) { bad++; Log.e(this, "paper_send", false, e.getClass().getSimpleName()); }
        return bad;
    }
}

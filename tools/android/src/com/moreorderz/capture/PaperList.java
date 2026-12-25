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
import java.io.File;
import java.text.SimpleDateFormat;
import java.util.ArrayList;
import java.util.Date;
import java.util.HashSet;
import java.util.List;
import java.util.Locale;
import java.util.Set;

/** The list on the phone (owner 24-12 18:17): new papers of WhatsApp Business. Tick → Send → they stand in Capture › To place. "Not business" takes a paper off the list. */
public class PaperList extends Activity {
    private LinearLayout l; private final Set<String> off = new HashSet<String>(); private volatile boolean busy; private TextView say; private final Handler h = new Handler(); private int shown;
    private int dp(int v) { return (int) (v * getResources().getDisplayMetrics().density + 0.5f); }

    @Override protected void onCreate(Bundle b) { super.onCreate(b); l = new LinearLayout(this); l.setOrientation(LinearLayout.VERTICAL); l.setPadding(dp(16), dp(20), dp(16), dp(28)); l.setBackgroundColor(Color.WHITE); ScrollView s = new ScrollView(this); s.setBackgroundColor(Color.WHITE); s.addView(l); setContentView(s); }
    @Override protected void onResume() { super.onResume(); Agent.bubbleVisible(false); if (!busy) { Papers.scan(this); draw(); } }

    @Override protected void onPause() { Agent.bubbleVisible(true); super.onPause(); }
    private TextView text(String t, int size, String col, boolean bold) { TextView v = new TextView(this); v.setText(t); v.setTextSize(size); v.setTextColor(Color.parseColor(col)); v.getPaint().setFakeBoldText(bold); v.setPadding(0, dp(4), 0, dp(4)); l.addView(v); return v; }
    private Button btn(String t, boolean main, View.OnClickListener on) { Button b = new Button(this); b.setText(t); b.setAllCaps(false); b.setTextSize(16); b.setOnClickListener(on); if (main) { b.setTextColor(Color.WHITE); b.setBackgroundColor(Color.parseColor("#0F766E")); }
        LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT); p.topMargin = dp(10); l.addView(b, p); return b; }

    private void draw() {
        l.removeAllViews(); final List<Papers.P> ps = Papers.waiting(this); text("Papers from WhatsApp Business", 22, "#0F766E", true);
        if (!Door.open(this)) { text("This phone is not connected to MoreOrderz yet. Press the button, sign in once in the small window, then come back.", 15, "#B7791F", false); btn("Connect this phone", true, new View.OnClickListener() { public void onClick(View v) { startActivity(new Intent(PaperList.this, Go.class).setAction(Go.CONNECT)); } }); }
        if (!Papers.on(this)) { text("Looking for papers is switched off.", 15, "#52606D", false); btn("Switch it on", true, new View.OnClickListener() { public void onClick(View v) { getSharedPreferences("mo", 0).edit().putBoolean("papers", true).apply(); Papers.scan(PaperList.this); draw(); } }); return; }
        if (!Papers.readable(this)) text("The WhatsApp Business folder cannot be read. In the MoreOrderz agent press 5 \"Allow files\". In WhatsApp Business: Settings › Storage and data › Media auto-download › Documents.", 15, "#B7791F", false);
        text(ps.isEmpty() ? "Nothing new. A PDF, Excel, Word or CSV that comes in WhatsApp Business will stand here by itself." : "Nothing has left the phone yet. Take the tick off what should not go, then press Send.", 15, "#52606D", false);
        int q = Papers.queued(this).size(); if (q > 0) text("⏳ " + q + (q == 1 ? " paper goes by itself" : " papers go by themselves") + " as soon as there is internet.", 15, "#0F766E", true);
        SimpleDateFormat df = new SimpleDateFormat("d MMM HH:mm", Locale.ENGLISH); final List<Papers.P> show = ps.size() > 60 ? new ArrayList<Papers.P>(ps.subList(0, 60)) : ps; shown = show.size();
        final Button[] go = new Button[1];
        for (final Papers.P p : show) {
            LinearLayout r = new LinearLayout(this); r.setOrientation(LinearLayout.HORIZONTAL); r.setPadding(0, dp(6), 0, dp(6));
            CheckBox c = new CheckBox(this); c.setText(p.name() + "\n" + df.format(new Date(p.at)) + " · " + (p.size > 1048576 ? (p.size / 1048576) + " MB" : Math.max(1, p.size / 1024) + " KB")); c.setTextSize(15); c.setTextColor(Color.parseColor("#1F2933")); c.setChecked(!off.contains(p.id()));
            c.setOnCheckedChangeListener(new CompoundButton.OnCheckedChangeListener() { public void onCheckedChanged(CompoundButton b, boolean on) { if (on) off.remove(p.id()); else off.add(p.id()); if (go[0] != null) label(go[0], show); } });
            r.addView(c, new LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.WRAP_CONTENT, 1));
            Button n = new Button(this); n.setText("Not business"); n.setAllCaps(false); n.setTextSize(13); n.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { if (busy) return; Papers.mark(PaperList.this, p.id(), 'N'); draw(); Agent.papers(PaperList.this); } }); r.addView(n); l.addView(r);
        }
        if (ps.size() > show.size()) text("… and " + (ps.size() - show.size()) + " more – they come up when these are done.", 14, "#52606D", false);
        if (!show.isEmpty()) { go[0] = btn("", true, new View.OnClickListener() { public void onClick(View v) { send(show, (Button) v); } }); label(go[0], show); }
        say = text("", 15, "#0F766E", false);
        btn("Close", false, new View.OnClickListener() { public void onClick(View v) { finish(); } });
    }
    private int ticked(List<Papers.P> ps) { int n = 0; for (Papers.P p : ps) if (!off.contains(p.id())) n++; return n; }
    private void label(Button b, List<Papers.P> ps) { int n = ticked(ps); b.setText(n == 0 ? "Tick what should go" : "Send " + n + " to MoreOrderz"); b.setEnabled(n > 0 && Door.open(this)); }

    private void send(List<Papers.P> show, final Button b) {
        if (busy) return; if (Papers.sending) { say.setText("One moment – what waited for the internet is going now. Press Send again."); return; } busy = true; Papers.sending = true; b.setEnabled(false); final List<Papers.P> ps = new ArrayList<Papers.P>(); for (Papers.P p : show) if (!off.contains(p.id())) ps.add(p);
        new Thread(new Runnable() { public void run() { int ok = 0, later = 0; String err = null;
            for (int i = 0; i < ps.size(); i++) { final int k = i + 1; final Papers.P p = ps.get(i); h.post(new Runnable() { public void run() { if (say != null) say.setText("Sending " + k + " of " + ps.size() + " – " + p.name()); } });
                try { if (later > 0) { Papers.queue(PaperList.this, p); later++; continue; } Door.send(PaperList.this, new File(p.path), Papers.mime(p.name())); Papers.sent(PaperList.this, p); ok++; }
                catch (SecurityException e) { err = "This phone is not connected any more – connect it again."; Door.set(PaperList.this, "", ""); break; }
                catch (java.io.IOException e) { Papers.queue(PaperList.this, p); later++; Log.e(PaperList.this, "paper_send", false, "no internet – kept, goes by itself"); }
                catch (Exception e) { err = "MoreOrderz did not take \"" + p.name() + "\" (" + String.valueOf(e.getMessage()).split(" ")[0] + ") – it stays in the list."; Log.e(PaperList.this, "paper_send", false, String.valueOf(e.getMessage())); } }
            if (later > 0) err = "No internet now: " + later + (later == 1 ? " is kept and goes by itself" : " are kept and go by themselves") + ". No need to send again." + (err == null ? "" : " " + err);
            Papers.sending = false; final int n = ok; final String m = err; Log.e(PaperList.this, "paper_send", m == null, n + " of " + ps.size());
            h.post(new Runnable() { public void run() { busy = false; draw(); say.setText((n > 0 ? n + " sent – they wait for your OK in Capture › To place. " : "") + (m == null ? "" : m)); Agent.papers(PaperList.this); } });
        } }).start();
    }
}

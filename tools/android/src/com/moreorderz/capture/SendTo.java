package com.moreorderz.capture;

import android.app.Activity;
import android.app.AlertDialog;
import android.content.ClipData;
import android.content.ClipboardManager;
import android.content.DialogInterface;
import android.content.Intent;
import android.graphics.Bitmap;
import android.graphics.BitmapFactory;
import android.graphics.Color;
import android.graphics.drawable.GradientDrawable;
import android.net.Uri;
import android.os.Bundle;
import android.os.Handler;
import android.text.Editable;
import android.text.TextWatcher;
import android.view.Gravity;
import android.view.View;
import android.view.Window;
import android.widget.AdapterView;
import android.widget.ArrayAdapter;
import android.widget.Button;
import android.widget.EditText;
import android.widget.ImageView;
import android.widget.LinearLayout;
import android.widget.ListView;
import android.widget.ScrollView;
import android.widget.TextView;
import java.io.File;
import java.io.InputStream;
import java.util.ArrayList;
import java.util.List;

/**
 * Owner 25-12 16:35: one agent, one logo – here he chooses where a thing goes: MoreOrderz · MY TOOL · Both. It asks once more in plain words, then holds
 * it 10 seconds (Undo). "Mark it or place it myself" is the MoreOrderz window as before. Not connected to MY TOOL → that window opens at once, as before.
 */
public class SendTo extends Activity {
    private static final String GREEN = "#0F766E", INK = "#1F2933", MUTED = "#52606D", AMBER = "#8A5A00";
    private final List<File> files = new ArrayList<File>(); private final List<String> names = new ArrayList<String>(), mimes = new ArrayList<String>(); private String text = "", problem = ""; private boolean clip, kept; private int dest, hint, kind; private boolean picked;      // picked: he chose the kind himself; else each file is named by its own name
    private String order = "", note = "", phase = "choose"; private final List<String> ids = new ArrayList<String>();
    private LinearLayout l; private final Handler h = new Handler(); private final Runnable again = new Runnable() { public void run() { if (!phase.equals("going")) return; String n = sig(); if (n.equals(sig) && clock != null) { clock.setText(secs()); h.removeCallbacks(this); h.postDelayed(this, 500); } else draw(); } };
    /* the screen is built anew only when something really changed – a button under his finger must not be swapped every half second */
    private TextView clock; private String sig = ""; private String sig() { StringBuilder b = new StringBuilder(); for (Out.I i : Out.all(this)) if (ids.contains(i.id)) b.append(i.id).append(i.due > 0).append(SendTo.status(i)); return b.toString(); }
    private String secs() { long left = 0; for (Out.I i : Out.all(this)) if (ids.contains(i.id) && i.due > 0) { left = Math.max(left, i.due - System.currentTimeMillis()); } return "Goes in " + (Math.max(0, left) + 999) / 1000 + " seconds"; }
    private int dp(int v) { return (int) (v * getResources().getDisplayMetrics().density + 0.5f); }

    @Override protected void onCreate(Bundle b) {
        super.onCreate(b); requestWindowFeature(Window.FEATURE_NO_TITLE); Intent in = getIntent(); String act = in == null ? "" : String.valueOf(in.getAction());
        if (!MyTool.open(this) && !Intent.ACTION_SEND_MULTIPLE.equals(act)) { old(); return; }      // several files at once: this window takes them, also for MoreOrderz alone
        l = new LinearLayout(this); l.setOrientation(LinearLayout.VERTICAL); l.setPadding(dp(18), dp(16), dp(18), dp(18)); l.setBackgroundColor(Color.WHITE); ScrollView s = new ScrollView(this); s.setBackgroundColor(Color.WHITE); s.addView(l); setContentView(s);
        getWindow().setLayout((int) (getResources().getDisplayMetrics().widthPixels * 0.96), android.view.WindowManager.LayoutParams.WRAP_CONTENT); getWindow().setGravity(Gravity.BOTTOM); setFinishOnTouchOutside(false);
        if ("android.intent.action.PROCESS_TEXT".equals(act)) { CharSequence w = in.getCharSequenceExtra("android.intent.extra.PROCESS_TEXT"); text = w == null ? "" : w.toString(); }
        else if (Intent.ACTION_SEND_MULTIPLE.equals(act)) { ArrayList<Uri> us = in.getParcelableArrayListExtra(Intent.EXTRA_STREAM); load(us == null ? new ArrayList<Uri>() : us, null); return; }
        else if (Intent.ACTION_SEND.equals(act) && in.getParcelableExtra(Intent.EXTRA_STREAM) != null) { load(just((Uri) in.getParcelableExtra(Intent.EXTRA_STREAM)), in.getType()); return; }
        else if (Intent.ACTION_SEND.equals(act)) { CharSequence w = in.getCharSequenceExtra(Intent.EXTRA_TEXT); text = w == null ? "" : w.toString(); }
        else if (Go.SHOT.equals(act)) { load(just(in.getData()), null); return; }
        else if (Go.LAST.equals(act)) { Uri u = Go.latestPicture(this); if (u != null) { load(just(u), null); return; } problem = "No picture was found on the phone."; }
        else { clip = true; text(l, "One moment…", 16, INK, false); return; }      // the copied words are read once this window has the focus (Android's rule)
        ready();
    }
    /** Not connected to MY TOOL: nothing to choose – the MoreOrderz window, as he knows it. */
    private void old() { Intent g = new Intent(getIntent()).setClass(this, Go.class).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP | Intent.FLAG_GRANT_READ_URI_PERMISSION); startActivity(g); finish(); }
    @Override public void onWindowFocusChanged(boolean has) { super.onWindowFocusChanged(has); if (!has || !clip) return; clip = false;
        try { ClipboardManager cm = (ClipboardManager) getSystemService(CLIPBOARD_SERVICE); ClipData cd = cm.getPrimaryClip(); if (cd != null && cd.getItemCount() > 0) { ClipData.Item it = cd.getItemAt(0); if (it.getUri() != null && String.valueOf(getContentResolver().getType(it.getUri())).startsWith("image/")) { load(just(it.getUri()), null); return; } else { CharSequence w = it.coerceToText(this); text = w == null ? "" : w.toString(); } } } catch (Exception e) { }
        if (text.trim().isEmpty() && files.isEmpty() && getIntent().getStringExtra(Intent.EXTRA_TEXT) != null) text = getIntent().getStringExtra(Intent.EXTRA_TEXT);
        if (text.startsWith("mytoolbasket://")) text = "";      // the connect code is a key, never something to send
        if (text.trim().isEmpty() && files.isEmpty()) problem = "Nothing is copied yet."; ready(); }

    private static ArrayList<Uri> just(Uri u) { ArrayList<Uri> l = new ArrayList<Uri>(); if (u != null) l.add(u); return l; }
    /** Copied in the background: a big file, or one that Drive has to fetch first, must not freeze the window. */
    private void load(final List<Uri> us, final String type) { l.removeAllViews(); text(l, us.size() > 1 ? "Taking " + us.size() + " files…" : "One moment…", 16, INK, false); btn(l, "✕ Not now", false, new View.OnClickListener() { public void onClick(View v) { finish(); } });
        new Thread(new Runnable() { public void run() { for (Uri u : us) { if (gone) break; take(u, type); } h.post(new Runnable() { public void run() { if (gone) { for (File f : files) Out.drop(f); return; } ready(); } }); } }).start(); }
    private volatile boolean gone;
    private void take(Uri u, String type) {
        if (u == null) return; try { if ("file".equals(u.getScheme())) { String p = new File(String.valueOf(u.getPath())).getCanonicalPath(), me = "/" + getPackageName() + "/"; if (p.contains(me) && !p.contains(me + "cache/")) { problem = "This file cannot be sent."; return; } }      // our own settings are nobody's paper
             String n = null, m = "file".equals(u.getScheme()) ? null : getContentResolver().getType(u); if ("file".equals(u.getScheme())) n = u.getLastPathSegment(); else { android.database.Cursor c = getContentResolver().query(u, new String[] { "_display_name" }, null, null, null); if (c != null) { if (c.moveToFirst()) n = c.getString(0); c.close(); } }
            if (n == null || n.isEmpty()) n = "from the phone"; if (m == null) m = type != null && type.indexOf('*') < 0 ? type : Seen.mimeOf(n.indexOf('.') < 0 ? n + "." : n); if (n.lastIndexOf('.') < 1) { String e = android.webkit.MimeTypeMap.getSingleton().getExtensionFromMimeType(m); if (e != null) n += "." + e; }
            InputStream in = getContentResolver().openInputStream(u); File f = Out.copy(this, in, n); if (f.length() == 0) { Out.drop(f); problem = "\"" + n + "\" is empty."; return; } files.add(f); names.add(n); mimes.add(m);
        } catch (Exception e) { problem = "A file could not be opened."; Log.e(this, "sendto_take", false, e.getClass().getSimpleName()); }
    }
    private boolean shown;
    private void ready() { shown = true; String n = names.isEmpty() ? "" : names.get(0); hint = files.isEmpty() ? Out.dest(this, "words", text) : Out.dest(this, n, ""); dest = MyTool.open(this) ? 0 : Out.MO; int w = Agent.want(); if (w > 0 && MyTool.open(this)) { dest = w; phase = "sure"; } Brief.watch.add(read); for (int i = 0; i < files.size(); i++) Brief.want(this, "s|" + files.get(i).getPath(), files.get(i), names.get(i)); kind = Out.kind(n.isEmpty() ? text : n); if (n.isEmpty() && kind == 0) kind = 9; draw(); Log.e(this, "sendto", true, files.size() + " files " + (text.isEmpty() ? "" : "words"));
        new Thread(new Runnable() { public void run() { MyTool.fresh(SendTo.this); } }).start(); }

    static TextView text(LinearLayout l, String t, int size, String col, boolean bold) { TextView v = new TextView(l.getContext()); v.setText(t); v.setTextSize(size); v.setTextColor(Color.parseColor(col)); v.getPaint().setFakeBoldText(bold); int p = (int) (4 * l.getResources().getDisplayMetrics().density); v.setPadding(0, p, 0, p); l.addView(v); return v; }
    static Button btn(LinearLayout l, String t, boolean main, View.OnClickListener on) { Button b = new Button(l.getContext()); b.setText(t); b.setAllCaps(false); b.setTextSize(16); b.setOnClickListener(on); float d = l.getResources().getDisplayMetrics().density; GradientDrawable g = new GradientDrawable(); g.setCornerRadius(12 * d); g.setColor(Color.parseColor(main ? GREEN : "#EEF2F1")); b.setBackground(g); b.setTextColor(main ? Color.WHITE : Color.parseColor(INK)); b.setMinHeight((int) (50 * d));
        LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT); p.topMargin = (int) (8 * d); l.addView(b, p); return b; }
    /** MoreOrderz · MY TOOL · Both */
    interface Pick { void pick(int d); }
    /** One row of buttons. now: chosen (green) · hint: my suggestion (green border) · two: MY TOOL is connected. */
    static void three(LinearLayout l, int now, int hint, boolean two, final Pick on) { LinearLayout r = new LinearLayout(l.getContext()); float d = l.getResources().getDisplayMetrics().density; String[] n = { "MoreOrderz", "MY TOOL", "Both" }; for (int i = 0; i < (two ? 3 : 1); i++) { final int k = i + 1; LinearLayout h = new LinearLayout(l.getContext()); h.setOrientation(LinearLayout.VERTICAL); Button b = btn(h, n[i], now == k, new View.OnClickListener() { public void onClick(View v) { on.pick(k); } }); b.setTextSize(15); b.setSingleLine(true); b.setPadding(0, 0, 0, 0); b.setContentDescription(n[i] + (now == k ? ", chosen" : hint == k ? ", suggested" : "")); if (hint == k && now != k) { GradientDrawable g = new GradientDrawable(); g.setCornerRadius(12 * d); g.setColor(Color.WHITE); g.setStroke((int) (2 * d), Color.parseColor(GREEN)); b.setBackground(g); b.setTextColor(Color.parseColor(GREEN)); } LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.WRAP_CONTENT, i == 0 ? 1.25f : 1); if (two && i < 2) p.rightMargin = (int) (6 * d); r.addView(h, p); } l.addView(r); }

    private String title() { return files.size() > 1 ? files.size() + " files" : files.size() == 1 ? names.get(0) : "“" + (text.length() > 120 ? text.substring(0, 120) + "…" : text) + "”"; }
    private void draw() {
        l.removeAllViews(); if (phase.equals("going")) { going(); return; }
        if (files.isEmpty() && text.trim().isEmpty()) { text(l, problem.isEmpty() ? "There is nothing to send." : problem, 17, INK, true); btn(l, "Close", false, new View.OnClickListener() { public void onClick(View v) { finish(); } }); return; }
        text(l, phase.equals("sure") ? "Send it?" : "Where should it go?", 20, GREEN, true); TextView t = text(l, title(), 16, INK, true); t.setMaxLines(3);
        if (files.size() == 1) says(l, "s|" + files.get(0).getPath());
        if (files.size() > 1) { StringBuilder b = new StringBuilder(); for (int i = 0; i < names.size(); i++) { String[] g = Brief.got(this, "s|" + files.get(i).getPath()); b.append("• ").append(names.get(i)); if (g != null && !g[0].isEmpty()) b.append("\n   ").append(g[0]).append(g[1].isEmpty() ? "" : " · " + g[1]); b.append('\n'); } text(l, b.toString().trim(), 14, MUTED, false).setMaxLines(12); }
        if (!problem.isEmpty()) text(l, problem, 14, AMBER, false);
        if (phase.equals("sure")) { sure(); return; }
        if (files.size() == 1 && mimes.get(0).startsWith("image/")) try { BitmapFactory.Options o = new BitmapFactory.Options(); o.inJustDecodeBounds = true; BitmapFactory.decodeFile(files.get(0).getPath(), o); o.inSampleSize = Math.max(1, Math.max(o.outWidth, o.outHeight) / 500); o.inJustDecodeBounds = false; Bitmap m = BitmapFactory.decodeFile(files.get(0).getPath(), o); ImageView i = new ImageView(this); i.setImageBitmap(m); i.setAdjustViewBounds(true); i.setMaxHeight(dp(170)); i.setScaleType(ImageView.ScaleType.FIT_START); l.addView(i); } catch (Throwable e) { }
        if (MyTool.open(this)) three(l, 0, hint, true, new Pick() { public void pick(int d) { dest = d; phase = "sure"; draw(); } });      // one press says where, the next one says yes
        else btn(l, "Send to MoreOrderz", true, new View.OnClickListener() { public void onClick(View v) { dest = Out.MO; phase = "sure"; draw(); } });
        if (files.size() < 2) btn(l, "✏ Mark it or place it myself (MoreOrderz)", false, new View.OnClickListener() { public void onClick(View v) { mark(); } });
        btn(l, "🧺 Keep it in the basket", false, new View.OnClickListener() { public void onClick(View v) { basket(); } });
        btn(l, "✕ Not now", false, new View.OnClickListener() { public void onClick(View v) { finish(); } });
    }
    private void basket() { if (kept) return; kept = true; if (files.isEmpty()) { Tray.words(this, text, "Share"); finish(); return; } final List<Uri> us = new ArrayList<Uri>(); for (File f : files) us.add(Uri.fromFile(f)); final android.content.Context c = getApplicationContext(); Tray.many(c, us, "Share", new Runnable() { public void run() { for (File f : files) Out.drop(f); } }); finish(); }
    private String what() { return files.size() > 1 && !picked ? "read from each file" : MyTool.KINDS[kind]; }
    /** What the phone read in it: the kind and the goods, under it amount · cartons · pieces. */
    private void says(LinearLayout l, String id) { String[] g = Brief.got(this, id); if (g == null) { if (Brief.can(names.get(0), files.get(0).length())) text(l, "Reading it…", 14, MUTED, false); return; } if (!g[0].isEmpty()) text(l, g[0], 15, GREEN, true).setMaxLines(3); if (!g[1].isEmpty()) text(l, g[1], 14, INK, false).setMaxLines(3); }
    private final Runnable read = new Runnable() { public void run() { if (gone || isFinishing() || !shown || phase.equals("going")) return; if (files.size() == 1 && !picked && kind == 0) kind = Out.kind(names.get(0), Brief.kind(SendTo.this, "s|" + files.get(0).getPath())); if (hint == Out.MO && files.size() == 1 && MyTool.open(SendTo.this) && !Brief.kind(SendTo.this, "s|" + files.get(0).getPath()).isEmpty()) hint = Out.dest(SendTo.this, names.get(0), Brief.kind(SendTo.this, "s|" + files.get(0).getPath())); draw(); } };
    interface Text { void got(String s); }
    /** His open orders by their number and his own names; a box to search. */
    static void orders(final Activity a, final Text on) { final List<String> all = MyTool.orders(a), show = new ArrayList<String>(); LinearLayout v = new LinearLayout(a); v.setOrientation(LinearLayout.VERTICAL); final EditText q = new EditText(a); q.setHint("Search: number or name"); q.setSingleLine(true); v.addView(q); ListView w = new ListView(a); final ArrayAdapter<String> ad = new ArrayAdapter<String>(a, android.R.layout.simple_list_item_1, show); w.setAdapter(ad); v.addView(w, new LinearLayout.LayoutParams(-1, (int) (340 * a.getResources().getDisplayMetrics().density)));
        final Runnable fill = new Runnable() { public void run() { String s = q.getText().toString().trim().toLowerCase(); show.clear(); show.add("No order – MY TOOL's Inbox"); for (String o : all) if (s.isEmpty() || o.toLowerCase().contains(s)) show.add(o); ad.notifyDataSetChanged(); } }; fill.run();
        q.addTextChangedListener(new TextWatcher() { public void beforeTextChanged(CharSequence s, int x, int y, int z) { } public void onTextChanged(CharSequence s, int x, int y, int z) { fill.run(); } public void afterTextChanged(Editable e) { } });
        final AlertDialog d = new AlertDialog.Builder(a).setTitle("Which order in MY TOOL?").setView(v).setNegativeButton("Close", null).show(); w.setOnItemClickListener(new AdapterView.OnItemClickListener() { public void onItemClick(AdapterView<?> p, View x, int i, long id) { d.dismiss(); on.got(i == 0 ? "" : show.get(i)); } }); }

    /** Asked once more, in plain words. */
    private void sure() {
        text(l, "→ " + Out.to(dest), 18, GREEN, true); if ((dest & Out.MO) != 0) text(l, "MoreOrderz: it waits in “To place” for your OK.", 14, MUTED, false);
        if ((dest & Out.MT) != 0) text(l, "MY TOOL: " + (order.isEmpty() ? "it waits in the Inbox" : "on order " + order) + " · " + what(), 14, MUTED, false);
        btn(l, "Yes, send", true, new View.OnClickListener() { public void onClick(View v) { go(); } });
        if ((dest & Out.MT) != 0) { text(l, "Only if you want – for MY TOOL:", 14, MUTED, true);
            btn(l, order.isEmpty() ? "Order: none – it waits in its Inbox" : "Order: " + order, false, new View.OnClickListener() { public void onClick(View v) { orders(SendTo.this, new Text() { public void got(String s) { order = s; draw(); } }); } });
            btn(l, "What it is: " + what(), false, new View.OnClickListener() { public void onClick(View v) { new AlertDialog.Builder(SendTo.this).setTitle("What is it?").setItems(MyTool.KINDS, new DialogInterface.OnClickListener() { public void onClick(DialogInterface d, int i) { kind = i; picked = true; draw(); } }).show(); } });
            btn(l, note.isEmpty() ? "Add a note" : "Note: " + note, false, new View.OnClickListener() { public void onClick(View v) { final EditText e = new EditText(SendTo.this); e.setText(note); new AlertDialog.Builder(SendTo.this).setTitle("Note for MY TOOL").setView(e).setPositiveButton("OK", new DialogInterface.OnClickListener() { public void onClick(DialogInterface d, int i) { note = e.getText().toString().replaceAll("\\s+", " ").trim(); if (note.length() > 160) note = note.substring(0, 160); draw(); } }).show(); } }); }
        btn(l, "No, go back", false, new View.OnClickListener() { public void onClick(View v) { phase = "choose"; draw(); } });
    }
    private void go() {
        if (kept) return; kept = true; String k = MyTool.KINDS[kind];
        if (files.isEmpty()) ids.add(Out.add(this, null, "Words", "text/plain", text, dest, k, order, note, "").id);
        for (int i = 0; i < files.size(); i++) { ids.add(Out.add(this, files.get(i), names.get(i), mimes.get(i), "", dest, files.size() > 1 && !picked ? MyTool.KINDS[Out.kind(names.get(i), Brief.kind(this, "s|" + files.get(i).getPath()))] : k, order, note, "").id); }
        phase = "going"; Out.watch.add(again); draw();
    }
    private void going() {
        List<Out.I> is = new ArrayList<Out.I>(); for (String id : ids) { Out.I i = Out.one(this, id); if (i != null) is.add(i); } if (is.isEmpty()) { finish(); return; } clock = null; sig = sig();
        boolean gone = true, open = false, bad = false, hold = false; for (Out.I i : is) { if (i.due > 0) hold = true; gone &= !i.arrived() && !i.open() && (i.mo.equals("B") || i.mt.equals("B")); open |= i.open(); bad |= i.mo.equals("E") || i.mt.equals("E"); }
        h.removeCallbacks(again);
        if (hold) { clock = text(l, secs(), 20, GREEN, true); clock.setImportantForAccessibility(View.IMPORTANT_FOR_ACCESSIBILITY_NO); text(l, title() + "\n→ " + Out.to(dest), 15, INK, false).setMaxLines(4);
            btn(l, "↩ Undo – do not send", true, new View.OnClickListener() { public void onClick(View v) { int n = 0; for (String id : ids) if (Out.undo(SendTo.this, id)) n++; android.widget.Toast.makeText(SendTo.this, n == ids.size() ? "Nothing was sent – it lies in the basket." : "It was already on its way – take it back in the list.", android.widget.Toast.LENGTH_LONG).show(); finish(); } });
            btn(l, "Send now", false, new View.OnClickListener() { public void onClick(View v) { for (String id : ids) Out.now(SendTo.this, id); } }); btn(l, "Close (it goes by itself)", false, new View.OnClickListener() { public void onClick(View v) { finish(); } }); h.postDelayed(again, 500); return; }
        text(l, gone ? "Taken back" : open ? "On its way" : bad ? "Not everywhere" : "Done", 20, bad ? AMBER : GREEN, true); int n = 0; for (Out.I i : is) { if (n++ >= 6) break; if (is.size() > 1) text(l, i.name, 14, INK, true).setMaxLines(1); text(l, status(i), 15, INK, false); }
        if (bad) btn(l, "Try again", false, new View.OnClickListener() { public void onClick(View v) { for (String id : ids) Out.again(SendTo.this, id); } });
        if (!gone && (!open || waits(is))) btn(l, "↩ Take it back", false, new View.OnClickListener() { public void onClick(View v) { back(SendTo.this, ids, null); } });
        btn(l, "Close", true, new View.OnClickListener() { public void onClick(View v) { finish(); } }); if (open) h.postDelayed(again, 1500);
    }
    private static boolean waits(List<Out.I> is) { for (Out.I i : is) if (!i.moErr.isEmpty() || !i.mtErr.isEmpty()) return true; return false; }
    /** One line for each tool. */
    static String status(Out.I i) { StringBuilder b = new StringBuilder(); if (!i.mo.equals("-")) b.append(i.mo.equals("S") ? i.again ? "✓ MoreOrderz – it had this one already" : "✓ MoreOrderz – waits in “To place”" : i.mo.equals("B") ? "↩ MoreOrderz – taken back" : i.mo.equals("E") ? "✗ " + i.moErr : "⏳ MoreOrderz" + (i.moErr.isEmpty() ? "" : " – " + i.moErr));
        if (!i.mt.equals("-")) { if (b.length() > 0) b.append('\n'); b.append(i.mt.equals("S") ? "✓ MY TOOL – " + (i.placed.isEmpty() ? "in the Inbox" : "on " + i.placed.substring(i.placed.indexOf(':') + 1)) + (i.look.isEmpty() ? "" : " (" + i.look + ")") : i.mt.equals("B") ? "↩ MY TOOL – taken back" : i.mt.equals("E") ? "✗ " + i.mtErr : "⏳ MY TOOL" + (i.mtErr.isEmpty() ? "" : " – " + i.mtErr)); } return b.toString(); }
    /** Asks, takes back from every tool it reached, says plainly what stayed. */
    static void back(final Activity a, final List<String> ids, final Runnable after) { new AlertDialog.Builder(a).setTitle("Take it back?").setMessage("It goes out of the tools it reached. What somebody has already worked on there stays.").setNegativeButton("No", null).setPositiveButton("Yes, take it back", new DialogInterface.OnClickListener() { public void onClick(DialogInterface d, int w) { android.widget.Toast.makeText(a, "Taking it back…", android.widget.Toast.LENGTH_SHORT).show(); new Thread(new Runnable() { public void run() {
        final StringBuilder s = new StringBuilder(); for (String id : ids) { String x = Out.back(a.getApplicationContext(), id); if (!x.isEmpty()) s.append(x).append('\n'); } new Handler(android.os.Looper.getMainLooper()).post(new Runnable() { public void run() { if (a.isFinishing()) { android.widget.Toast.makeText(a.getApplicationContext(), s.length() == 0 ? "Taken back." : s.toString().trim(), android.widget.Toast.LENGTH_LONG).show(); return; } new AlertDialog.Builder(a).setTitle(s.length() == 0 ? "Taken back" : "Not everything came back").setMessage(s.length() == 0 ? "It is no longer in the tools." : s.toString().trim()).setPositiveButton("OK", null).show(); if (after != null) after.run(); Agent.papers(a.getApplicationContext()); } }); } }).start(); } }).show(); }

    /** The MoreOrderz window with the picture tools and "Where does it go?" – as before. */
    private void mark() { Intent g = new Intent(this, Go.class).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP).setAction(Intent.ACTION_SEND); if (files.isEmpty()) g.setType("text/plain").putExtra(Intent.EXTRA_TEXT, text); else { kept = true; g.setType(mimes.get(0)).putExtra(Intent.EXTRA_STREAM, Uri.fromFile(files.get(0))); } startActivity(g); finish(); }
    @Override protected void onResume() { super.onResume(); Agent.cover(SendTo.this, true); }
    @Override protected void onPause() { Agent.cover(SendTo.this, false); super.onPause(); }
    @Override protected void onDestroy() { boolean loading = l != null && !shown; gone = true; Out.watch.remove(again); Brief.watch.remove(read); if (!loading) h.removeCallbacksAndMessages(null); if (!kept && !loading) for (File f : files) Out.drop(f); super.onDestroy(); }
}

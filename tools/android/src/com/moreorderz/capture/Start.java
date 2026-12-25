package com.moreorderz.capture;

import android.app.Activity;
import android.content.Context;
import android.content.Intent;
import android.graphics.Color;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.provider.Settings;
import android.view.View;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.CheckBox;
import android.widget.CompoundButton;
import android.widget.ScrollView;
import android.widget.SeekBar;
import android.widget.TextView;

/** Opening the app: three presses once – Display over other apps · Photos · Start the agent. Then it stays on (also after a restart). */
public class Start extends Activity {
    private TextView state; private Button b1, b2, b3, b4, b5, b6;

    /** The older MY TOOL Basket app: its own tab at the edge and its own card look like this agent, but are not. */
    static final String BASKET = "com.vartleaves.mytool.basket"; static boolean basket(Context c) { try { return c.getPackageManager().getApplicationInfo(BASKET, 0).enabled; } catch (Exception e) { return false; } }
    static void startAgent(Context c) {
        Intent s = new Intent(c, Agent.class);
        try { if (Build.VERSION.SDK_INT >= 26) Context.class.getMethod("startForegroundService", Intent.class).invoke(c, s); else c.startService(s); } catch (Exception e) { try { c.startService(s); } catch (Exception x) { } }
    }
    private boolean photos() { return Build.VERSION.SDK_INT < 23 || checkSelfPermission(Build.VERSION.SDK_INT >= 33 ? "android.permission.READ_MEDIA_IMAGES" : "android.permission.READ_EXTERNAL_STORAGE") == 0 || checkSelfPermission("android.permission.READ_EXTERNAL_STORAGE") == 0; }
    private int dp(int v) { return (int) (v * getResources().getDisplayMetrics().density + 0.5f); }

    private Button btn(LinearLayout l, String t, View.OnClickListener on) {
        Button b = new Button(this); b.setText(t); b.setAllCaps(false); b.setTextSize(16); b.setOnClickListener(on);
        LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT); p.topMargin = dp(10); l.addView(b, p); return b;
    }

    @Override protected void onCreate(Bundle s) {
        super.onCreate(s);
        LinearLayout l = new LinearLayout(this); l.setOrientation(LinearLayout.VERTICAL); l.setPadding(dp(20), dp(24), dp(20), dp(24)); l.setBackgroundColor(Color.WHITE);
        String ver = ""; try { ver = getPackageManager().getPackageInfo(getPackageName(), 0).versionName; } catch (Exception e) { }
        TextView h = new TextView(this); h.setText("MoreOrderz agent  v" + ver); h.setTextSize(24); h.setTextColor(Color.parseColor("#0F766E")); h.getPaint().setFakeBoldText(true); l.addView(h);
        TextView t = new TextView(this); t.setTextSize(15); t.setTextColor(Color.parseColor("#1F2933")); t.setPadding(0, dp(8), 0, dp(4));
        t.setText("Stays on your screen as the small round MoreOrderz logo (dull when you are not using it).\n\nIt does not ask. When you select words or a file, or take a screenshot, a small sign stands on the logo for a few seconds: 📝 words, 📄 file, 🖼 picture. Tap the logo within two minutes: everything you took stands there – words AND picture.\n\nOn top of that menu: MoreOrderz, MY TOOL or Both. \"Choose a file\" takes one or many.\n\n• Papers from WhatsApp Business gather in one list, with one quiet reminder a day.\n• No internet? Press Send once – it goes by itself later.\n• One agent for both tools: connect MY TOOL below (7), then every thing asks MoreOrderz, MY TOOL or both – with Undo and Take it back.\n\nPress these once:");
        l.addView(t); int top = l.getChildCount();
        b1 = btn(l, "1. Allow \"Display over other apps\"", new View.OnClickListener() { public void onClick(View v) {
            try { startActivity(new Intent("android.settings.action.MANAGE_OVERLAY_PERMISSION", Uri.parse("package:" + getPackageName()))); } catch (Exception e) { startActivity(new Intent(Settings.ACTION_SETTINGS)); } } });
        b2 = btn(l, "2. Allow photos (to notice a screenshot)", new View.OnClickListener() { public void onClick(View v) {
            if (Build.VERSION.SDK_INT >= 23) requestPermissions(Build.VERSION.SDK_INT >= 33 ? new String[] { "android.permission.READ_MEDIA_IMAGES", "android.permission.READ_EXTERNAL_STORAGE", "android.permission.POST_NOTIFICATIONS" } : new String[] { "android.permission.READ_EXTERNAL_STORAGE" }, 1); } });
        b3 = btn(l, "3. Start the agent", new View.OnClickListener() { public void onClick(View v) {
            boolean on = !getSharedPreferences("mo", 0).getBoolean("on", false);
            getSharedPreferences("mo", 0).edit().putBoolean("on", on).apply();
            if (on) startAgent(Start.this); else startService(new Intent(Start.this, Agent.class).setAction("stop"));
            refresh(); } });
        b5 = btn(l, "4. Let it see what I select (Accessibility)", new View.OnClickListener() { public void onClick(View v) {
            try { startActivity(new Intent(Settings.ACTION_ACCESSIBILITY_SETTINGS)); } catch (Exception e) { } } });
        TextView h5 = new TextView(this); h5.setTextSize(13); h5.setTextColor(Color.parseColor("#52606D")); h5.setPadding(dp(4), dp(4), dp(4), 0);
        h5.setText("In Accessibility: Installed apps → \"MoreOrderz agent – see what I select\" → On. If it is grey: open \"App info\" (button below) → ⋮ top right → \"Allow restricted settings\", then try again. It looks only at the words you select – nothing is sent until you press Send.");
        l.addView(h5);
        btn(l, "5. Allow files (it takes a selected PDF / Word / CSV itself)", new View.OnClickListener() { public void onClick(View v) {      // owner 11-12 02:41
            try { startActivity(new Intent("android.settings.MANAGE_APP_ALL_FILES_ACCESS_PERMISSION", Uri.parse("package:" + getPackageName()))); }
            catch (Exception e) { try { startActivity(new Intent("android.settings.MANAGE_ALL_FILES_ACCESS_PERMISSION")); } catch (Exception e2) { startActivity(new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:" + getPackageName()))); } } } });
        b6 = btn(l, "6. Connect this phone (messages on top, papers)", new View.OnClickListener() { public void onClick(View v) { startActivity(new Intent(Start.this, Go.class).setAction(Go.CONNECT)); } });      // owner 24-12
        btn(l, MyTool.open(this) ? "✓ MY TOOL is connected" : "7. Connect MY TOOL (one agent for both)", new View.OnClickListener() { public void onClick(View v) { startActivity(new Intent(Start.this, Link.class)); } });      // owner 25-12
        if (basket(this)) { TextView bk = new TextView(this); bk.setTextSize(14); bk.setTextColor(Color.parseColor("#8A5A00")); bk.setPadding(dp(4), dp(12), dp(4), 0); bk.setText("The older \"MY TOOL Basket\" app is on this phone too. The blue or green tab at the edge of the screen, and its card, come from that app – it never offers \"Both\". To make it quiet: open it › Settings and help › take the tick off \"Keep a thin tab…\" and \"Show the card by itself…\"."); l.addView(bk);
            btn(l, "Open MY TOOL Basket (to make it quiet)", new View.OnClickListener() { public void onClick(View v) { try { startActivity(getPackageManager().getLaunchIntentForPackage(BASKET)); } catch (Exception e) { } } }); }
        btn(l, "📄 Papers from WhatsApp Business", new View.OnClickListener() { public void onClick(View v) { startActivity(new Intent(Start.this, PaperList.class)); } });
        final CheckBox pw = new CheckBox(this); pw.setText("Look for new papers (PDF, Excel, Word) in WhatsApp Business – they wait in the list, nothing goes by itself"); pw.setTextSize(14); pw.setChecked(Papers.on(this)); pw.setOnCheckedChangeListener(new CompoundButton.OnCheckedChangeListener() { public void onCheckedChanged(CompoundButton b, boolean on) { getSharedPreferences("mo", 0).edit().putBoolean("papers", on).apply(); Agent.papers(Start.this); } }); l.addView(pw);
        final CheckBox pb = new CheckBox(this); pb.setText("Also in the ordinary WhatsApp"); pb.setTextSize(14); pb.setChecked(Papers.both(this)); pb.setOnCheckedChangeListener(new CompoundButton.OnCheckedChangeListener() { public void onCheckedChanged(CompoundButton b, boolean on) { getSharedPreferences("mo", 0).edit().putBoolean("papers_wa", on).apply(); } }); l.addView(pb);
        b4 = btn(l, "Samsung: keep it running (Battery → Unrestricted) · App info", new View.OnClickListener() { public void onClick(View v) {
            try { startActivity(new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:" + getPackageName()))); } catch (Exception e) { } } });
        btn(l, "Open the small window now", new View.OnClickListener() { public void onClick(View v) { startActivity(new Intent(Start.this, Go.class).setAction(Go.BUBBLE)); } });
        btn(l, "🧪 Test everything (sends a report to the developer)", new View.OnClickListener() { public void onClick(View v) { selfTest(); } });
        Log.e(this, "app_open", true, "");
        state = new TextView(this); state.setTextSize(14); state.setPadding(0, dp(14), 0, 0); l.addView(state);
        final CheckBox qt = new CheckBox(this); qt.setText("Quiet – never ask, only a small sign on the logo (off = the bar asks every time, as before)"); qt.setTextSize(15); qt.setChecked(Look.quiet(this)); qt.setOnCheckedChangeListener(new CompoundButton.OnCheckedChangeListener() { public void onCheckedChanged(CompoundButton b, boolean on) { Look.quiet(Start.this, on); } }); l.addView(qt, top);
        for (final String pkg : Look.nevers(this).split(" ")) if (!pkg.isEmpty()) btn(l, "🔔 Look in " + Look.app(this, pkg) + " again", new View.OnClickListener() { public void onClick(View v) { Look.never(Start.this, pkg, false); v.setVisibility(View.GONE); } });
        final View lookTop = look(l);
        final ScrollView sv = new ScrollView(this); sv.addView(l); setContentView(sv);
        if (getIntent() != null && getIntent().getBooleanExtra("look", false)) sv.post(new Runnable() { public void run() { sv.smoothScrollTo(0, lookTop.getTop()); } });
    }

    /** Can it read other apps' files (WhatsApp Documents, Downloads)? */
    private boolean files() {
        try { if (Build.VERSION.SDK_INT >= 30) return (Boolean) android.os.Environment.class.getMethod("isExternalStorageManager").invoke(null); } catch (Exception e) { }
        return Build.VERSION.SDK_INT < 23 || checkSelfPermission("android.permission.READ_EXTERNAL_STORAGE") == 0;
    }

    private void refresh() {
        boolean ov = Agent.canOverlay(this), ph = photos(), on = getSharedPreferences("mo", 0).getBoolean("on", false);
        b1.setText((ov ? "✓ " : "1. ") + "Display over other apps" + (ov ? " – allowed" : " – allow")); b2.setText((ph ? "✓ " : "2. ") + "Photos" + (ph ? " – allowed" : " – allow (to notice a screenshot)"));
        b3.setText(on ? "✓ Agent is ON – press to switch it off" : "3. Start the agent");
        String acc = Settings.Secure.getString(getContentResolver(), "enabled_accessibility_services"); boolean sel = acc != null && acc.contains(getPackageName());
        b5.setText(sel ? "✓ Sees what I select – on" : "4. Let it see what I select (Accessibility)");
        b6.setText(Door.open(this) ? "✓ Connected" + (Door.who(this).isEmpty() ? "" : " as " + Door.who(this)) : "6. Connect this phone (messages on top, papers)");
        state.setText(!ov ? "Press 1 first – without it the bubble cannot show over other apps." : !ph ? "Without 2 the bubble works, but a screenshot is not noticed by itself." : on ? "All set. The MO bubble is on your screen; take a screenshot to try." : "Press 3 to start.");
        state.setTextColor(Color.parseColor(on && ov ? "#1F7A4D" : "#B7791F"));
        if (on && ov) startAgent(this);
    }

    /** Owner 10-12 09:31: the settings are inside the agent – the round logo (size · how dull when not in use · hidden) and the asking bar (where · how wide · how long · how large the words). Every change shows at once. */
    private View look(final LinearLayout l) {
        TextView h = new TextView(this); h.setText("⚙ How it looks on this phone"); h.setTextSize(19); h.setTextColor(Color.parseColor("#0F766E")); h.getPaint().setFakeBoldText(true); h.setPadding(0, dp(26), 0, 0); l.addView(h);
        TextView t = new TextView(this); t.setTextSize(13); t.setTextColor(Color.parseColor("#52606D")); t.setText("Move a slider – the round logo and the bar change at once. The logo is bright while you touch it and goes dull 4 seconds later."); l.addView(t);
        sub(l, "The round logo");
        slide(l, "Size", "lk_size", 32, 96, Look.size(this), "", false);
        slide(l, "How much it shows when not in use", "lk_idle", 10, 100, Look.idle(this), "%", false);
        final CheckBox hide = new CheckBox(this); hide.setText("Hide the round logo (it comes up only for a moment when it has something; open this app to show it again)"); hide.setTextSize(15); hide.setChecked(Look.hidden(this));
        hide.setOnCheckedChangeListener(new CompoundButton.OnCheckedChangeListener() { public void onCheckedChanged(CompoundButton b, boolean on) { Look.hide(Start.this, on); Agent.applyLook(); } }); l.addView(hide);
        sub(l, "The reminder once a day"); slide(l, "From what hour", "rem_hour", 0, 23, Look.hour(this), ":00", false);
        sub(l, "The asking bar (only when Quiet is off)");
        final TextView pl = new TextView(this); pl.setTextSize(15); pl.setTextColor(Color.parseColor("#1F2933")); pl.setText("Where it shows"); l.addView(pl);
        LinearLayout row = new LinearLayout(this); row.setOrientation(LinearLayout.HORIZONTAL); final Button[] at = new Button[3]; final String[] names = { "Top", "Middle", "Bottom" };
        for (int i = 0; i < 3; i++) { final int k = i; Button b = new Button(this); b.setAllCaps(false); b.setText(names[i]); at[i] = b;
            b.setOnClickListener(new View.OnClickListener() { public void onClick(View v) { Look.set(Start.this, "lk_bpos", k); mark(at); Agent.sampleBar(); } });
            row.addView(b, new LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.WRAP_CONTENT, 1)); }
        l.addView(row); mark(at);
        slide(l, "How wide", "lk_bw", 55, 100, Look.width(this), "%", true);
        slide(l, "How long it stays", "lk_bs", 4, 40, Look.secs(this), " s", true);
        slide(l, "Size of the words", "lk_bt", 12, 22, Look.text(this), "", true);
        btn(l, "Show the bar now", new View.OnClickListener() { public void onClick(View v) { Agent.sampleBar(); } });
        btn(l, "Back to the normal look", new View.OnClickListener() { public void onClick(View v) { Look.normal(Start.this); Agent.applyLook(); recreate(); } });
        return h;
    }
    private void sub(LinearLayout l, String s) { TextView t = new TextView(this); t.setText(s); t.setTextSize(16); t.setTextColor(Color.parseColor("#1F2933")); t.getPaint().setFakeBoldText(true); t.setPadding(0, dp(16), 0, dp(2)); l.addView(t); }
    private void mark(Button[] at) { int on = Look.pos(this); for (int i = 0; i < at.length; i++) { at[i].setTextColor(i == on ? Color.WHITE : Color.parseColor("#1F2933")); at[i].setBackgroundColor(i == on ? Color.parseColor("#0F766E") : Color.parseColor("#E4E7EB")); } }
    private void slide(LinearLayout l, final String name, final String key, final int lo, int hi, int now, final String unit, final boolean bar) {
        final TextView t = new TextView(this); t.setTextSize(15); t.setTextColor(Color.parseColor("#1F2933")); t.setPadding(0, dp(10), 0, 0); t.setText(name + ": " + now + unit); l.addView(t);
        SeekBar s = new SeekBar(this); s.setMax(hi - lo); s.setProgress(now - lo); s.setPadding(dp(14), dp(8), dp(14), dp(8));
        s.setOnSeekBarChangeListener(new SeekBar.OnSeekBarChangeListener() {
            public void onProgressChanged(SeekBar b, int v, boolean user) { if (!user) return; Look.set(Start.this, key, lo + v); t.setText(name + ": " + (lo + v) + unit); if (!bar) Agent.applyLook(); }
            public void onStartTrackingTouch(SeekBar b) { }
            public void onStopTrackingTouch(SeekBar b) { if (bar) Agent.sampleBar(); } });
        l.addView(s, new LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT));
    }

    /** Owner 05-12 03:22: one press checks every part and reports it (✓ / ✗ on the screen, the same to the developer); then the screen test starts. */
    private void selfTest() {
        boolean ov = Agent.canOverlay(this), ph = photos(), on = getSharedPreferences("mo", 0).getBoolean("on", false);
        String acc = Settings.Secure.getString(getContentResolver(), "enabled_accessibility_services"); boolean sel = acc != null && acc.contains(getPackageName());
        boolean bub = Agent.self != null && Agent.self.hasBubble();
        String r = (ov ? "✓" : "✗") + " Display over other apps\n" + (ph ? "✓" : "✗") + " Photos\n" + (on ? "✓" : "✗") + " Agent switched on\n" + (bub ? "✓" : "✗") + " Round logo on the screen\n" + (sel ? "✓" : "✗") + " Accessibility (select words / pictures\n" + (files() ? "✓" : "✗") + " Files (a selected PDF / Word / CSV)\n" + (Papers.readable(this) ? "✓" : "✗") + " WhatsApp Business papers\n" + (Door.open(this) ? "✓" : "✗") + " Connected (messages on top)\n…now the screen test: press \"Start now\" – the small window must open with this screen in the editor.";
        state.setText(r); state.setTextColor(Color.parseColor("#1F2933"));
        Log.e(this, "selftest", ov && ph && on && bub && sel, "overlay=" + ov + " photos=" + ph + " on=" + on + " bubble=" + bub + " papers=" + Papers.readable(this) + " door=" + Door.open(this) + " access=" + sel + " acc_list=" + (acc == null ? "none" : acc.replaceAll("[^/:A-Za-z0-9._]", "").replaceAll(".{0,0}", "")));
        Log.flush(this);
        h.postDelayed(new Runnable() { public void run() { startActivity(new Intent(Start.this, Shot.class)); } }, 2500);
    }
    private final android.os.Handler h = new android.os.Handler();

    @Override protected void onResume() { super.onResume(); refresh(); }
    @Override public void onRequestPermissionsResult(int c, String[] p, int[] r) { refresh(); }
}

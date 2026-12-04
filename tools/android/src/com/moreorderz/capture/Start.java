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
import android.widget.ScrollView;
import android.widget.TextView;

/** Opening the app: three presses once – Display over other apps · Photos · Start the agent. Then it stays on (also after a restart). */
public class Start extends Activity {
    private TextView state; private Button b1, b2, b3, b4, b5;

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
        t.setText("Stays on your screen as a small MO bubble.\n\n• Select words anywhere → it asks at once: send them to MoreOrderz? (button 4)\n• Take a screenshot → it asks at once: send it to MoreOrderz?\n• Tap MO → what you copied, or your latest screenshot, is already in.\n• Share a picture → MoreOrderz.\n\nA small window says what it is and where it goes – Do it / Keep it – and you are back where you were.\n\nPress these once:");
        l.addView(t);
        b1 = btn(l, "1. Allow \"Display over other apps\"", new View.OnClickListener() { public void onClick(View v) {
            try { startActivity(new Intent("android.settings.action.MANAGE_OVERLAY_PERMISSION", Uri.parse("package:" + getPackageName()))); } catch (Exception e) { startActivity(new Intent(Settings.ACTION_SETTINGS)); } } });
        b2 = btn(l, "2. Allow photos (to notice a screenshot)", new View.OnClickListener() { public void onClick(View v) {
            if (Build.VERSION.SDK_INT >= 23) requestPermissions(Build.VERSION.SDK_INT >= 33 ? new String[] { "android.permission.READ_MEDIA_IMAGES", "android.permission.READ_EXTERNAL_STORAGE", "android.permission.POST_NOTIFICATIONS" } : new String[] { "android.permission.READ_EXTERNAL_STORAGE" }, 1); } });
        b3 = btn(l, "3. Start the agent", new View.OnClickListener() { public void onClick(View v) {
            boolean on = !getSharedPreferences("mo", 0).getBoolean("on", false);
            getSharedPreferences("mo", 0).edit().putBoolean("on", on).apply();
            if (on) startAgent(Start.this); else startService(new Intent(Start.this, Agent.class).setAction("stop"));
            refresh(); } });
        b5 = btn(l, "4. Select words anywhere → it asks at once (Accessibility)", new View.OnClickListener() { public void onClick(View v) {
            try { startActivity(new Intent(Settings.ACTION_ACCESSIBILITY_SETTINGS)); } catch (Exception e) { } } });
        TextView h5 = new TextView(this); h5.setTextSize(13); h5.setTextColor(Color.parseColor("#52606D")); h5.setPadding(dp(4), dp(4), dp(4), 0);
        h5.setText("In Accessibility: Installed apps → \"MoreOrderz agent – see what I select\" → On. If it is grey: open \"App info\" (button below) → ⋮ top right → \"Allow restricted settings\", then try again. It looks only at the words you select – nothing is sent until you press Send.");
        l.addView(h5);
        b4 = btn(l, "Samsung: keep it running (Battery → Unrestricted) · App info", new View.OnClickListener() { public void onClick(View v) {
            try { startActivity(new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:" + getPackageName()))); } catch (Exception e) { } } });
        btn(l, "Open the small window now", new View.OnClickListener() { public void onClick(View v) { startActivity(new Intent(Start.this, Go.class).setAction(Go.BUBBLE)); } });
        btn(l, "🧪 Test everything (sends a report to the developer)", new View.OnClickListener() { public void onClick(View v) { selfTest(); } });
        Log.e(this, "app_open", true, "");
        state = new TextView(this); state.setTextSize(14); state.setPadding(0, dp(14), 0, 0); l.addView(state);
        ScrollView sv = new ScrollView(this); sv.addView(l); setContentView(sv);
    }

    private void refresh() {
        boolean ov = Agent.canOverlay(this), ph = photos(), on = getSharedPreferences("mo", 0).getBoolean("on", false);
        b1.setText((ov ? "✓ " : "1. ") + "Display over other apps" + (ov ? " – allowed" : " – allow")); b2.setText((ph ? "✓ " : "2. ") + "Photos" + (ph ? " – allowed" : " – allow (to notice a screenshot)"));
        b3.setText(on ? "✓ Agent is ON – press to switch it off" : "3. Start the agent");
        String acc = Settings.Secure.getString(getContentResolver(), "enabled_accessibility_services"); boolean sel = acc != null && acc.contains(getPackageName());
        b5.setText(sel ? "✓ Select words anywhere → it asks at once – on" : "4. Select words anywhere → it asks at once (Accessibility)");
        state.setText(!ov ? "Press 1 first – without it the bubble cannot show over other apps." : !ph ? "Without 2 the bubble works, but a screenshot is not noticed by itself." : on ? "All set. The MO bubble is on your screen; take a screenshot to try." : "Press 3 to start.");
        state.setTextColor(Color.parseColor(on && ov ? "#1F7A4D" : "#B7791F"));
        if (on && ov) startAgent(this);
    }

    /** Owner 05-12 03:22: one press checks every part and reports it (✓ / ✗ on the screen, the same to the developer); then the screen test starts. */
    private void selfTest() {
        boolean ov = Agent.canOverlay(this), ph = photos(), on = getSharedPreferences("mo", 0).getBoolean("on", false);
        String acc = Settings.Secure.getString(getContentResolver(), "enabled_accessibility_services"); boolean sel = acc != null && acc.contains(getPackageName());
        boolean bub = Agent.self != null && Agent.self.hasBubble();
        String r = (ov ? "✓" : "✗") + " Display over other apps\n" + (ph ? "✓" : "✗") + " Photos\n" + (on ? "✓" : "✗") + " Agent switched on\n" + (bub ? "✓" : "✗") + " MO bubble on the screen\n" + (sel ? "✓" : "✗") + " Accessibility (select words / pictures)\n…now the screen test: press \"Start now\" – the small window must open with this screen in the editor.";
        state.setText(r); state.setTextColor(Color.parseColor("#1F2933"));
        Log.e(this, "selftest", ov && ph && on && bub && sel, "overlay=" + ov + " photos=" + ph + " on=" + on + " bubble=" + bub + " access=" + sel + " acc_list=" + (acc == null ? "none" : acc.replaceAll("[^/:A-Za-z0-9._]", "").replaceAll(".{0,0}", "")));
        Log.flush(this);
        h.postDelayed(new Runnable() { public void run() { startActivity(new Intent(Start.this, Shot.class)); } }, 2500);
    }
    private final android.os.Handler h = new android.os.Handler();

    @Override protected void onResume() { super.onResume(); refresh(); }
    @Override public void onRequestPermissionsResult(int c, String[] p, int[] r) { refresh(); }
}

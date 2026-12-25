package com.moreorderz.capture;

import android.app.Activity;
import android.content.ClipData;
import android.content.ClipboardManager;
import android.content.Intent;
import android.net.Uri;
import android.os.Bundle;
import android.os.Handler;
import java.util.ArrayList;

/**
 * A window nobody sees: it puts something into the basket and is gone (26-12 03:50: one tap, he goes on with what he was doing).
 * - after the agent pressed another app's own Copy: Android lets only a window in front read what was copied;
 * - Share › "MoreOrderz basket" and the selection menu › "Basket": one or many things of any app.
 */
public class Clip extends Activity {
    static final String TAKE = "com.moreorderz.capture.TAKE"; private boolean read, busy;
    @Override protected void onCreate(Bundle b) {
        super.onCreate(b); overridePendingTransition(0, 0); Agent.cover(this, true); Intent in = getIntent(); String act = in == null ? "" : String.valueOf(in.getAction());
        if (TAKE.equals(act)) { read = true; new Handler().postDelayed(new Runnable() { public void run() { if (read) { read = false; words(null); } } }, 2500); return; }      // read once the window has the focus
        String from = "Share"; ArrayList<Uri> us = new ArrayList<Uri>(); CharSequence w = null;
        try { if (Intent.ACTION_SEND_MULTIPLE.equals(act)) { ArrayList<Uri> l = in.getParcelableArrayListExtra(Intent.EXTRA_STREAM); if (l != null) us.addAll(l); } else if (Intent.ACTION_SEND.equals(act)) { Uri u = (Uri) in.getParcelableExtra(Intent.EXTRA_STREAM); if (u != null) us.add(u); else w = in.getCharSequenceExtra(Intent.EXTRA_TEXT); } else if ("android.intent.action.PROCESS_TEXT".equals(act)) w = in.getCharSequenceExtra("android.intent.extra.PROCESS_TEXT"); } catch (Exception e) { }
        for (int i = us.size() - 1; i >= 0; i--) if (own(us.get(i))) us.remove(i);
        if (us.isEmpty()) { words(w); return; } busy = true; Tray.many(this, us, from, new Runnable() { public void run() { end(); } });
    }
    /** Our own settings are nobody's paper. */
    private boolean own(Uri u) { try { if (u == null) return true; if (!"file".equals(u.getScheme())) return false; String p = new java.io.File(String.valueOf(u.getPath())).getCanonicalPath(), me = "/" + getPackageName() + "/"; return p.contains(me); } catch (Exception e) { return true; } }
    private void words(CharSequence w) { String s = w == null ? "" : w.toString().trim(); if (s.isEmpty() && getIntent().getStringExtra("known") != null) s = getIntent().getStringExtra("known"); String from = getIntent().getStringExtra("from"); if (s.startsWith("mytoolbasket://")) s = ""; if (s.isEmpty()) { Log.e(this, "take", false, "words empty"); Tray.say(this, "There was nothing to take – select it once more."); } else Tray.words(this, s, from == null ? "Share" : from); end(); }
    @Override public void onWindowFocusChanged(boolean has) { super.onWindowFocusChanged(has); if (!has || !read) return; read = false;
        try { ClipData cd = ((ClipboardManager) getSystemService(CLIPBOARD_SERVICE)).getPrimaryClip(); if (cd != null && cd.getItemCount() > 0) { ClipData.Item it = cd.getItemAt(0); if (it.getUri() != null && String.valueOf(getContentResolver().getType(it.getUri())).startsWith("image/")) { ArrayList<Uri> us = new ArrayList<Uri>(); us.add(it.getUri()); busy = true; Tray.many(this, us, getIntent().getStringExtra("from"), new Runnable() { public void run() { end(); } }); return; } words(it.coerceToText(this)); return; } } catch (Exception e) { } words(null); }
    private void end() { busy = false; finish(); overridePendingTransition(0, 0); }
    @Override protected void onDestroy() { Agent.cover(this, false); super.onDestroy(); }
}

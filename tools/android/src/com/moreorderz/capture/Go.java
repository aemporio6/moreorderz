package com.moreorderz.capture;

import android.app.Activity;
import android.content.Intent;
import android.net.Uri;
import android.os.Bundle;
import android.widget.Toast;

/** THE BIG PLAN 2.5: words chosen anywhere on the phone → "MoreOrderz" → the Capture screen of the tool, with the words already in it. */
public class Go extends Activity {
    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        Intent in = getIntent(); String act = in == null ? null : in.getAction();
        CharSequence words = null;
        if ("android.intent.action.PROCESS_TEXT".equals(act)) words = in.getCharSequenceExtra("android.intent.extra.PROCESS_TEXT");
        else if (Intent.ACTION_SEND.equals(act)) words = in.getCharSequenceExtra(Intent.EXTRA_TEXT);
        String url = getString(R.string.base_url) + "/#/capture";
        if (words != null && words.length() > 0) {
            String w = words.toString(); if (w.length() > 3000) w = w.substring(0, 3000);
            url += "?text=" + Uri.encode(w);
        }
        try { startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(url)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)); }
        catch (Exception e) { Toast.makeText(this, "Open " + getString(R.string.base_url) + " in the browser", Toast.LENGTH_LONG).show(); }
        finish();
    }
}

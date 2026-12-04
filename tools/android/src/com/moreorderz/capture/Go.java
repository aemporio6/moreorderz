package com.moreorderz.capture;

import android.app.Activity;
import android.content.Intent;
import android.graphics.Color;
import android.graphics.drawable.ColorDrawable;
import android.net.Uri;
import android.os.Bundle;
import android.util.DisplayMetrics;
import android.view.Gravity;
import android.view.Window;
import android.webkit.JavascriptInterface;
import android.webkit.WebChromeClient;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;

/**
 * THE BIG PLAN 2.5 + owner 04-12 17:43 (8.2d): words chosen anywhere on the phone → "MoreOrderz" (or Share → MoreOrderz) →
 * a SMALL MoreOrderz window opens OVER the same screen (not the tool): what it is, where it goes, Do it / Keep it – then it closes
 * and the person is back where he was. The first time he signs in once inside the window (or connects the phone); it stays.
 * Only the INTERNET right (given at install, no question). A floating bubble on every screen would need "Display over other apps" – not used.
 */
public class Go extends Activity {
    private WebView web;

    public class Bridge {
        @JavascriptInterface public void close() { runOnUiThread(new Runnable() { public void run() { finish(); } }); }
        @JavascriptInterface public void open(final String url) { runOnUiThread(new Runnable() { public void run() {
            try { startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(url)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)); } catch (Exception e) { } finish(); } }); }
    }

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        requestWindowFeature(Window.FEATURE_NO_TITLE);
        Intent in = getIntent(); String act = in == null ? null : in.getAction();
        CharSequence words = null;
        if ("android.intent.action.PROCESS_TEXT".equals(act)) words = in.getCharSequenceExtra("android.intent.extra.PROCESS_TEXT");
        else if (Intent.ACTION_SEND.equals(act)) words = in.getCharSequenceExtra(Intent.EXTRA_TEXT);
        String url = getString(R.string.base_url) + "/#/capture?mini=1";
        if (words != null && words.length() > 0) { String w = words.toString(); if (w.length() > 3000) w = w.substring(0, 3000); url += "&text=" + Uri.encode(w); }

        web = new WebView(this);
        WebSettings s = web.getSettings(); s.setJavaScriptEnabled(true); s.setDomStorageEnabled(true); s.setDatabaseEnabled(true);
        s.setUserAgentString(s.getUserAgentString() + " MoreOrderzMini/2");
        web.setWebViewClient(new WebViewClient() {
            @Override public boolean shouldOverrideUrlLoading(WebView v, String u) {      // our own pages stay in the window; anything else opens outside
                if (u.startsWith(getString(R.string.base_url))) return false;
                try { startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(u)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)); } catch (Exception e) { } return true; }
        });
        web.setWebChromeClient(new WebChromeClient());
        web.addJavascriptInterface(new Bridge(), "MoAndroid");
        setContentView(web);
        Window win = getWindow(); win.setBackgroundDrawable(new ColorDrawable(Color.WHITE));
        DisplayMetrics m = getResources().getDisplayMetrics();
        win.setLayout((int) (m.widthPixels * 0.94), (int) (m.heightPixels * 0.72)); win.setGravity(Gravity.BOTTOM); win.setDimAmount(0.45f);
        setFinishOnTouchOutside(true);
        web.loadUrl(url);
    }

    @Override public void onBackPressed() { if (web != null && web.canGoBack()) web.goBack(); else finish(); }
    @Override protected void onDestroy() { if (web != null) { web.destroy(); web = null; } super.onDestroy(); }
}

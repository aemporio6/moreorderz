package com.moreorderz.capture;

import android.app.Activity;
import android.content.ClipData;
import android.content.ClipboardManager;
import android.content.Intent;
import android.graphics.Bitmap;
import android.graphics.BitmapFactory;
import android.graphics.Color;
import android.graphics.drawable.ColorDrawable;
import android.net.Uri;
import android.os.Bundle;
import android.util.Base64;
import android.util.DisplayMetrics;
import android.view.Gravity;
import android.view.Window;
import android.webkit.JavascriptInterface;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import java.io.ByteArrayOutputStream;
import java.io.InputStream;

/**
 * The small MoreOrderz window OVER the same screen (8.2d, owner 04-12 20:39): words chosen (selection menu), shared words / a shared picture,
 * a screenshot the agent noticed (Send), or the copied words when the MO bubble is tapped → what it is, where it goes, Do it / Keep it → closes,
 * the person is back where he was. The first time he signs in once inside it; it stays.
 */
public class Go extends Activity {
    static final String BUBBLE = "com.moreorderz.capture.BUBBLE", SHOT = "com.moreorderz.capture.SHOT", LAST = "com.moreorderz.capture.LAST", PICK = "com.moreorderz.capture.PICK", CONNECT = "com.moreorderz.capture.CONNECT";
    private WebView web; private String image; private boolean waitClip; private String base; private ValueCallback<Uri[]> pick;

    public class Bridge {
        @JavascriptInterface public void close() { runOnUiThread(new Runnable() { public void run() { finish(); } }); }
        @JavascriptInterface public void open(final String url) { runOnUiThread(new Runnable() { public void run() {
            try { startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(url)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)); } catch (Exception e) { } finish(); } }); }
        @JavascriptInterface public void log(String event, boolean ok, String detail) { Log.e(Go.this, "web_" + event, ok, detail); }      // the page reports its steps too
        /* owner 24-12: once, from the page where he is signed in – this phone's own key for the agent (messages on top, papers from the list) */
        @JavascriptInterface public boolean needKey() { return !Door.open(Go.this); }
        @JavascriptInterface public String phone() { return android.os.Build.MODEL; }
        @JavascriptInterface public void setKey(String key, String who) { if (key == null || !key.matches("mod_[0-9a-f]{64}")) return; Door.set(Go.this, key, who); Log.e(Go.this, "connected", true, ""); if (getIntent() != null && CONNECT.equals(getIntent().getAction())) runOnUiThread(new Runnable() { public void run() { android.widget.Toast.makeText(Go.this, "This phone is connected", android.widget.Toast.LENGTH_LONG).show(); finish(); } }); }
        @JavascriptInterface public String pendingImage() { String x = image; image = null; return x == null ? "" : x; }      // a screenshot / shared picture, read once
    }

    /** A picture made small enough (longest side 1800 px, JPEG) to travel into the page. */
    private String readImage(Uri u) {
        try {
            BitmapFactory.Options o = new BitmapFactory.Options(); o.inJustDecodeBounds = true; InputStream in = getContentResolver().openInputStream(u); BitmapFactory.decodeStream(in, null, o); in.close();
            int s = 1; while (Math.max(o.outWidth, o.outHeight) / s > 1800) s *= 2;
            BitmapFactory.Options o2 = new BitmapFactory.Options(); o2.inSampleSize = s; in = getContentResolver().openInputStream(u); Bitmap b = BitmapFactory.decodeStream(in, null, o2); in.close();
            if (b == null) return null; ByteArrayOutputStream out = new ByteArrayOutputStream(); b.compress(Bitmap.CompressFormat.JPEG, 85, out);
            return "data:image/jpeg;base64," + Base64.encodeToString(out.toByteArray(), Base64.NO_WRAP);
        } catch (Exception e) { return null; }
    }

    /** Any other file (a PDF invoice, a document) as it is – up to 15 MB; its name travels with it after a "|". */
    private String readFile(Uri u, String mime) {
        try { String name = "shared file";
            if ("file".equals(u.getScheme())) name = u.getLastPathSegment();      // the agent found the file itself (owner 11-12 02:41)
            else { android.database.Cursor c = getContentResolver().query(u, new String[] { "_display_name" }, null, null, null); if (c != null) { if (c.moveToFirst() && c.getString(0) != null) name = c.getString(0); c.close(); } }
            InputStream in = getContentResolver().openInputStream(u); ByteArrayOutputStream out = new ByteArrayOutputStream(); byte[] buf = new byte[65536]; int n;
            while ((n = in.read(buf)) > 0) { out.write(buf, 0, n); if (out.size() > 15 * 1024 * 1024) { in.close(); return null; } } in.close();
            return name.replace("|", " ") + "|data:" + (mime == null ? "application/octet-stream" : mime) + ";base64," + Base64.encodeToString(out.toByteArray(), Base64.NO_WRAP);
        } catch (Exception e) { return null; }
    }

    /** This window is only once on the phone. Opened again while it still stands behind: the new thing, never the one from before (26-12). */
    private static boolean fresh; @Override protected void onNewIntent(Intent i) { super.onNewIntent(i); setIntent(i); fresh = true; recreate(); }
    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b); boolean turned = b != null && !fresh; fresh = false;
        requestWindowFeature(Window.FEATURE_NO_TITLE);
        base = getString(R.string.base_url);
        Intent in = getIntent(); String act = in == null ? null : in.getAction(); String type = in == null ? null : in.getType();
        if (PICK.equals(act) && turned) return;      // only the phone was turned: the file list is open already
        if (PICK.equals(act)) {      /* owner 11-12 16:07: the file could not be taken by itself – the phone's own picker (Recent first), never the share list */
            Intent p = new Intent(Intent.ACTION_OPEN_DOCUMENT).addCategory(Intent.CATEGORY_OPENABLE).setType(type != null && !type.isEmpty() ? type : "*/*");
            if ("image/*".equals(type) && android.os.Build.VERSION.SDK_INT >= 33) p = new Intent("android.provider.action.PICK_IMAGES").setType("image/*").putExtra("android.provider.extra.PICK_IMAGES_MAX", 50);      // the grid he knows from every chat app
            String nm = in.getStringExtra(Intent.EXTRA_TITLE); Log.e(this, "pick_open", true, "type=" + type);
            if (in.getBooleanExtra("many", false) && !"android.provider.action.PICK_IMAGES".equals(p.getAction())) p.putExtra("android.intent.extra.ALLOW_MULTIPLE", true); if (in.getBooleanExtra("again", false)) android.widget.Toast.makeText(this, "That app does not say which file it is – choose it here (Recent)", android.widget.Toast.LENGTH_LONG).show();
            if (nm != null) android.widget.Toast.makeText(this, "MoreOrderz: choose \"" + nm + "\" (Recent)", android.widget.Toast.LENGTH_LONG).show();
            try { startActivityForResult(p, 7); return; } catch (Exception x) { Log.e(this, "pick_open", false, x.getClass().getSimpleName()); }
        }
        CharSequence words = null; Uri pic = null;
        if ("android.intent.action.PROCESS_TEXT".equals(act)) words = in.getCharSequenceExtra("android.intent.extra.PROCESS_TEXT");
        else if (Intent.ACTION_SEND.equals(act) && in.getParcelableExtra(Intent.EXTRA_STREAM) != null) pic = (Uri) in.getParcelableExtra(Intent.EXTRA_STREAM);      // a picture, a PDF, any file shared
        else if (Intent.ACTION_SEND.equals(act)) words = in.getCharSequenceExtra(Intent.EXTRA_TEXT);
        else if (SHOT.equals(act)) pic = in.getData();
        else if (LAST.equals(act)) { pic = latestPicture(); if (pic == null) words = null; }      // 🖼 the newest picture or screenshot on the phone
        else if (BUBBLE.equals(act) || Intent.ACTION_MAIN.equals(act)) waitClip = true;      // the copied words are read once the window has the focus (Android's rule)
        Log.e(this, "window_open", true, "action=" + act + " words=" + (words != null) + " pic=" + (pic != null));
        if (pic != null) { String mt = "file".equals(pic.getScheme()) ? (type != null && !type.isEmpty() ? type : Seen.mimeOf(String.valueOf(pic.getLastPathSegment()))) : getContentResolver().getType(pic); image = mt != null && mt.startsWith("image/") ? readImage(pic) : readFile(pic, mt); Log.e(this, "picture_read", image != null, mt + " " + (image == null ? 0 : image.length()) + " chars"); }

        web = new WebView(this);
        WebSettings s = web.getSettings(); s.setJavaScriptEnabled(true); s.setDomStorageEnabled(true); s.setDatabaseEnabled(true);
        s.setUserAgentString(s.getUserAgentString() + " MoreOrderzMini/3");
        web.setWebViewClient(new WebViewClient() {
            @Override public void onPageFinished(WebView v, String u) { Log.e(Go.this, "page", true, u.replaceAll("[?&]text=[^&#]*", "&text=…")); }
            @Override public void onReceivedError(WebView v, int code, String desc, String u) { Log.e(Go.this, "page", false, code + " " + desc); }
            @Override public boolean shouldOverrideUrlLoading(WebView v, String u) {
                if (u.startsWith(base)) return false;
                try { startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(u)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)); } catch (Exception e) { } return true; }
        });
        web.setWebChromeClient(new WebChromeClient() {      // "Picture / file" inside the window opens the phone's gallery / files
            @Override public boolean onConsoleMessage(android.webkit.ConsoleMessage m) { if (m.messageLevel() == android.webkit.ConsoleMessage.MessageLevel.ERROR) Log.e(Go.this, "js_error", false, m.message() + " @" + m.lineNumber()); return false; }
            @Override public boolean onShowFileChooser(WebView v, ValueCallback<Uri[]> cb, FileChooserParams p) {
                if (pick != null) pick.onReceiveValue(null); pick = cb;
                try { startActivityForResult(p.createIntent(), 5); } catch (Exception e) { pick = null; return false; } return true; }
        });
        web.addJavascriptInterface(new Bridge(), "MoAndroid");
        setContentView(web);
        Window win = getWindow(); win.setBackgroundDrawable(new ColorDrawable(Color.WHITE));
        DisplayMetrics m = getResources().getDisplayMetrics();
        win.setLayout((int) (m.widthPixels * 0.94), (int) (m.heightPixels * 0.74)); win.setGravity(Gravity.BOTTOM); win.setDimAmount(0.45f);
        setFinishOnTouchOutside(true);
        if (!waitClip) load(words);
    }

    private void load(CharSequence words) {
        String url = base + "/#/capture?mini=1" + (image != null ? "&pic=1" : "");
        if (words != null && words.length() > 0) { String w = words.toString(); if (w.length() > 3000) w = w.substring(0, 3000); url += "&text=" + Uri.encode(w); }
        web.loadUrl(url);
    }

    @Override public void onWindowFocusChanged(boolean has) {
        super.onWindowFocusChanged(has);
        if (has && waitClip) { waitClip = false; CharSequence w = null;
            try { ClipboardManager cm = (ClipboardManager) getSystemService(CLIPBOARD_SERVICE); ClipData cd = cm.getPrimaryClip(); if (cd != null && cd.getItemCount() > 0) {
                ClipData.Item it = cd.getItemAt(0); if (it.getUri() != null && String.valueOf(getContentResolver().getType(it.getUri())).startsWith("image/")) image = readImage(it.getUri()); else w = it.coerceToText(this); } } catch (Exception e) { }
            if ((w == null || w.length() == 0) && getIntent() != null && getIntent().getStringExtra(Intent.EXTRA_TEXT) != null) w = getIntent().getStringExtra(Intent.EXTRA_TEXT);
            if ((w == null || w.length() == 0) && image == null) { Uri last = latestShot(); if (last != null) image = readImage(last); }      // nothing copied → the latest screenshot (last 15 minutes) is offered
            Log.e(this, "clipboard", w != null && w.length() > 0 || image != null, (w != null ? "words " + w.length() : "no words") + (image != null ? " + picture" : "")); load(w); }
    }

    private Uri latestPicture() { return latestPicture(this); }
    static Uri latestPicture(android.content.Context x) {
        android.database.Cursor c = null;
        try { c = x.getContentResolver().query(android.provider.MediaStore.Images.Media.EXTERNAL_CONTENT_URI, new String[] { "_id" }, null, null, "date_added DESC");
            if (c != null && c.moveToFirst()) return Uri.withAppendedPath(android.provider.MediaStore.Images.Media.EXTERNAL_CONTENT_URI, String.valueOf(c.getLong(0)));
        } catch (Exception e) { } finally { if (c != null) c.close(); }
        return null;
    }

    private Uri latestShot() {
        android.database.Cursor c = null;
        try { c = getContentResolver().query(android.provider.MediaStore.Images.Media.EXTERNAL_CONTENT_URI, new String[] { "_id", "_data", "date_added", "_display_name" }, null, null, "date_added DESC");
            for (int i = 0; c != null && c.moveToNext() && i < 5; i++) { String p = (String.valueOf(c.getString(1)) + " " + String.valueOf(c.getString(3))).toLowerCase();
                if (System.currentTimeMillis() / 1000 - c.getLong(2) > 900) break; if (p.contains("screenshot")) return Uri.withAppendedPath(android.provider.MediaStore.Images.Media.EXTERNAL_CONTENT_URI, String.valueOf(c.getLong(0))); }
        } catch (Exception e) { } finally { if (c != null) c.close(); }
        return null;
    }

    private Intent in0() { return getIntent() == null ? new Intent() : getIntent(); }
    @Override protected void onActivityResult(int req, int res, Intent data) {
        if (req == 7) { ClipData cd = res == RESULT_OK && data != null ? data.getClipData() : null; Uri u = cd != null && cd.getItemCount() == 1 ? cd.getItemAt(0).getUri() : res == RESULT_OK && data != null ? data.getData() : null; boolean many = cd != null && cd.getItemCount() > 1; Log.e(this, "pick_done", u != null || many, many ? cd.getItemCount() + " files" : "");
            if (in0().getBooleanExtra("tray", false)) { Agent.want(0); java.util.List<Uri> us = new java.util.ArrayList<Uri>(); if (cd != null) for (int i = 0; i < cd.getItemCount(); i++) us.add(cd.getItemAt(i).getUri()); else if (u != null) us.add(u); if (us.isEmpty()) { finish(); return; }
                android.widget.TextView t = new android.widget.TextView(this); t.setText(us.size() > 1 ? "Taking " + us.size() + " files…" : "One moment…"); t.setTextSize(16); t.setPadding(60, 50, 60, 50); setContentView(t); Tray.many(this, us, in0().getStringExtra("from") == null ? "Files" : in0().getStringExtra("from"), new Runnable() { public void run() { finish(); } }); return; }      // read while this window still holds the right to them
            if (many) { java.util.ArrayList<Uri> us = new java.util.ArrayList<Uri>(); for (int i = 0; i < cd.getItemCount() && i < 20; i++) us.add(cd.getItemAt(i).getUri()); startActivity(new Intent(this, SendTo.class).setAction(Intent.ACTION_SEND_MULTIPLE).putParcelableArrayListExtra(Intent.EXTRA_STREAM, us).setType("*/*").addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)); finish(); return; }
            if (u == null) Agent.want(0); else startActivity(new Intent(this, SendTo.class).setAction(Intent.ACTION_SEND).putExtra(Intent.EXTRA_STREAM, u).setType(getContentResolver().getType(u)).addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION));
            finish(); return; }
                if (req == 5 && pick != null) { pick.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(res, data)); pick = null; } else super.onActivityResult(req, res, data);
    }
    @Override protected void onResume() { super.onResume(); Agent.cover(Go.this, true); }
    @Override protected void onPause() { Agent.cover(Go.this, false); super.onPause(); }
    @Override public void onBackPressed() { if (web != null && web.canGoBack()) web.goBack(); else finish(); }
    @Override protected void onDestroy() { if (web != null) { web.destroy(); web = null; } super.onDestroy(); }
}

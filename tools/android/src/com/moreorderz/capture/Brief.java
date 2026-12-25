package com.moreorderz.capture;

import android.content.Context;
import android.content.SharedPreferences;
import android.graphics.Bitmap;
import android.graphics.Color;
import android.graphics.pdf.PdfRenderer;
import android.os.Handler;
import android.os.Looper;
import android.os.ParcelFileDescriptor;
import android.util.Base64;
import android.webkit.JavascriptInterface;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import java.io.ByteArrayOutputStream;
import java.io.File;
import java.io.InputStream;
import java.io.RandomAccessFile;
import java.util.ArrayList;
import java.util.HashSet;
import java.util.LinkedList;
import java.util.List;
import java.util.Set;
import java.util.zip.ZipEntry;
import java.util.zip.ZipFile;

/**
 * Owner 26-12 02:20: beside every file one line that says what it is – "Invoice · Toilet brush … · CNY 1,560.00 · 3 cartons · 156 pcs".
 * Read ON THE PHONE by assets/brief.js in a page nobody sees, without internet; one paper after the other. An answer is kept, so a paper is read once.
 * A paper that makes the reader stumble is left without a line – it is never tried a second time, and the list works as before.
 */
final class Brief {
    static final String KINDS = "pdf xlsx xls csv docx txt"; private static final int MAX = 15 * 1024 * 1024; private static final String V = "1|";      // V goes up when the reading gets better
    static final List<Runnable> watch = new ArrayList<Runnable>(); private static final Handler H = new Handler(Looper.getMainLooper()); private static final LinkedList<J> Q = new LinkedList<J>(); private static final Set<String> ASKED = new HashSet<String>();
    private static final class J { String id, name; File f; } private static volatile J now; private static WebView web; private static boolean ready;
    private static SharedPreferences sp(Context c) { return c.getSharedPreferences("brief", 0); }
    static String ext(String n) { return n.substring(n.lastIndexOf('.') + 1).toLowerCase(); }
    static boolean can(String name, long size) { return (" " + KINDS + " ").contains(" " + ext(name) + " ") && size > 0 && size <= MAX; }

    /** {line, facts, first words} – null while it has not been read yet; empty words when nothing could be said. */
    static String[] got(Context c, String id) { String s = sp(c).getString(V + id, null); if (s == null) return null; try { org.json.JSONObject j = new org.json.JSONObject(s); return new String[] { j.optString("line"), j.optString("facts"), j.optString("look") }; } catch (Exception e) { return new String[] { "", "", "" }; } }
    /** The kind only: "Invoice", "Packing list" … */
    static String kind(Context c, String id) { String[] g = got(c, id); if (g == null) return ""; int i = g[0].indexOf(" · "); return i > 0 ? g[0].substring(0, i) : g[0]; }

    /** Called on the main thread; every answer tells the watchers. */
    static void want(Context c, String id, File f, String name) {
        if (!can(name, f.length()) || sp(c).contains(V + id) || !ASKED.add(id)) return; J j = new J(); j.id = id; j.f = f; j.name = name; Q.add(j); next(c.getApplicationContext()); }
    private static void put(Context c, String id, String json) { sp(c).edit().putString(V + id, json).remove("try").apply(); }
    private static void next(final Context c) {
        if (now != null) return; H.removeCallbacks(rest); now = Q.poll(); if (now == null) { H.postDelayed(rest, 20000); return; }
        String t = sp(c).getString("try", null); if (t != null && !sp(c).contains(V + t)) { if (t.equals(sp(c).getString("fell", ""))) put(c, t, "{}"); else sp(c).edit().putString("fell", t).remove("try").apply(); }      // the app went away while reading this one: once more, then never again
        if (!now.f.exists() || sp(c).contains(V + now.id)) { now = null; next(c); return; }
        sp(c).edit().putString("try", now.id).commit(); H.removeCallbacks(late); lateC = c; H.postDelayed(late, 25000);
        try { if (web == null) make(c); else if (ready) run(); } catch (Throwable e) { finish(c, now.id, "{}", "no page " + e.getClass().getSimpleName()); }
    }
    private static Context lateC; private static final Runnable late = new Runnable() { public void run() { if (now != null) { drop(); finish(lateC, now.id, "{}", "too slow"); } } }, rest = new Runnable() { public void run() { drop(); } };
    private static void drop() { if (web != null) { try { web.destroy(); } catch (Exception e) { } web = null; ready = false; } }
    private static void run() { J j = now; if (j != null && web != null) web.evaluateJavascript("go(" + org.json.JSONObject.quote(j.id) + "," + org.json.JSONObject.quote(ext(j.name)) + "," + org.json.JSONObject.quote(j.name) + ")", null); }
    private static void finish(Context c, String id, String json, String why) {
        if (now == null || !now.id.equals(id)) return; H.removeCallbacks(late); put(c, id, json); boolean ok = json.contains("\"line\":\"") && !json.contains("\"line\":\"\""); Log.e(c, "brief", ok, ext(now.name) + (why == null ? "" : " " + why)); now = null;
        for (Runnable r : new ArrayList<Runnable>(watch)) r.run(); next(c); }

    private static void make(final Context c) {
        ready = false; web = new WebView(c); web.getSettings().setJavaScriptEnabled(true); web.getSettings().setBlockNetworkLoads(true); web.getSettings().setAllowContentAccess(false); final WebView me = web;
        web.addJavascriptInterface(new Object() {
            @JavascriptInterface public int size() { J j = now; return j == null ? 0 : (int) j.f.length(); }
            @JavascriptInterface public String part(int at) { J j = now; if (j == null) return ""; try { RandomAccessFile r = new RandomAccessFile(j.f, "r"); r.seek(at); byte[] b = new byte[(int) Math.min(384 * 1024, Math.max(0, r.length() - at))]; r.readFully(b); r.close(); return Base64.encodeToString(b, Base64.NO_WRAP); } catch (Exception e) { return ""; } }
            @JavascriptInterface public String xml(String n) { J j = now; if (j == null) return ""; try { ZipFile z = new ZipFile(j.f); try { ZipEntry e = z.getEntry(n); return e == null ? "" : new String(all(z.getInputStream(e), 12 * 1024 * 1024), "UTF-8"); } finally { z.close(); } } catch (Exception e) { return ""; } }
            @JavascriptInterface public String cmap(String n) { if (n == null || !n.matches("[A-Za-z0-9-]{1,40}")) return ""; try { return Base64.encodeToString(all(c.getAssets().open("cmaps/" + n + ".bcmap"), 1 << 20), Base64.NO_WRAP); } catch (Exception e) { return ""; } }
            @JavascriptInterface public void done(final String id, final String json) { H.post(new Runnable() { public void run() { String why = null; try { String e = new org.json.JSONObject(json).optString("err"); if (!e.isEmpty()) why = e; } catch (Exception e) { } finish(c, id, json, why); } }); }
        }, "MoA");
        web.setWebViewClient(new WebViewClient() {
            @Override public void onPageFinished(WebView v, String u) { if (v == web && !ready) { ready = true; Brief.run(); } }
            @Override public boolean shouldOverrideUrlLoading(WebView v, String u) { return true; }
            public boolean onRenderProcessGone(WebView v, android.webkit.RenderProcessGoneDetail d) { if (v == me) { drop(); if (now != null) finish(c, now.id, "{}", "reader gone"); } return true; }      // Android 8+: only the hidden page fell, never the agent
        });
        web.loadUrl("file:///android_asset/brief.html");
    }
    private static byte[] all(InputStream in, int max) throws java.io.IOException { try { ByteArrayOutputStream o = new ByteArrayOutputStream(); byte[] b = new byte[65536]; int n; while ((n = in.read(b)) > 0) { o.write(b, 0, n); if (o.size() > max) throw new java.io.IOException("big"); } return o.toByteArray(); } finally { in.close(); } }

    /** Lines of papers that are no longer on any list go. */
    static void tidy(Context c, Set<String> keep) { SharedPreferences.Editor e = sp(c).edit(); boolean any = false; if (sp(c).getAll().size() > 400) for (String k : sp(c).getAll().keySet()) if (!k.equals("try") && !(k.startsWith(V) && keep.contains(k.substring(V.length())))) { e.remove(k); any = true; } if (any) e.apply(); }

    /** The first page of a PDF as a picture (not on the main thread). */
    static synchronized Bitmap page(File f, int width) { ParcelFileDescriptor d = null; PdfRenderer r = null; try { d = ParcelFileDescriptor.open(f, ParcelFileDescriptor.MODE_READ_ONLY); r = new PdfRenderer(d); PdfRenderer.Page p = r.openPage(0); try { int hgt = Math.min(width * 3, Math.max(1, (int) ((long) width * p.getHeight() / Math.max(1, p.getWidth())))); Bitmap b = Bitmap.createBitmap(width, hgt, Bitmap.Config.ARGB_8888); b.eraseColor(Color.WHITE); p.render(b, null, null, PdfRenderer.Page.RENDER_MODE_FOR_DISPLAY); return b; } finally { p.close(); } } catch (Throwable e) { return null; } finally { try { if (r != null) r.close(); else if (d != null) d.close(); } catch (Exception e) { } } }
}

package com.moreorderz.capture;

import android.content.Context;
import java.io.BufferedInputStream;
import java.io.File;
import java.io.FileInputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;

/**
 * Owner 24-12 18:17: the agent talks to the tool by itself through the device door (/api/device/…) with the phone's own key. The key comes once from the
 * small window where he is signed in (Go.Bridge), stays on this phone only, and is switched off in the tool (Setup › My devices). It can ask "anything for me
 * now?" and hand in a paper he said yes to – nothing else.
 */
final class Door {
    static String key(Context c) { return c.getSharedPreferences("mo", 0).getString("door", ""); }
    static boolean open(Context c) { return key(c).startsWith("mod_"); }
    static String who(Context c) { return c.getSharedPreferences("mo", 0).getString("door_who", ""); }
    static void set(Context c, String key, String who) { c.getSharedPreferences("mo", 0).edit().putString("door", key == null ? "" : key).putString("door_who", who == null ? "" : who).apply(); }

    private static HttpURLConnection to(Context c, String path) throws Exception {
        HttpURLConnection h = (HttpURLConnection) new URL(path.startsWith("http") ? path : c.getString(R.string.base_url) + path).openConnection();
        h.setConnectTimeout(10000); h.setReadTimeout(60000); h.setRequestProperty("Accept", "application/json"); h.setRequestProperty("Authorization", "Device " + key(c)); return h;
    }
    private static String read(HttpURLConnection h) throws Exception {
        int code = h.getResponseCode(); InputStream in = code < 400 ? h.getInputStream() : h.getErrorStream(); String s = "";
        if (in != null) { java.util.Scanner sc = new java.util.Scanner(in, "UTF-8").useDelimiter("\\A"); s = sc.hasNext() ? sc.next() : ""; sc.close(); }
        h.disconnect(); if (code == 401) throw new SecurityException("401"); if (code >= 500 || code == 429) throw new Out.Busy(String.valueOf(code)); if (code >= 400) throw new RuntimeException(code + " " + (s.length() > 400 ? s.substring(0, 400) : s)); return s;
    }

    static String get(Context c, String path) throws Exception { return read(to(c, path)); }

    /** A button of a message: its own one-time address, no key needed. */
    static String press(Context c, String url) throws Exception {
        if (!url.startsWith(c.getString(R.string.base_url))) throw new SecurityException("address");
        HttpURLConnection h = to(c, url); h.setRequestMethod("POST"); h.setDoOutput(true); h.setFixedLengthStreamingMode(0); h.getOutputStream().close(); return read(h);
    }

    /** The host turns a paper away (403) when its NAME holds ' " ; or = – they go as look-alikes, the paper itself is not touched (owner 24-12 23:25). */
    static String safe(String n) { return n.replace('\'', '\u2019').replace('"', '\u201d').replace(';', ',').replace('=', '-').replace('\r', ' ').replace('\n', ' '); }

    /** One paper into Capture (it waits there for his OK, nothing is booked). */
    static String send(Context c, File f, String mime) throws Exception { return send(c, f, mime, f.getName()); }
    static String send(Context c, File f, String mime, String called) throws Exception {
        String b = "----mo" + System.currentTimeMillis(); String name = safe(called);
        byte[] head = ("--" + b + "\r\nContent-Disposition: form-data; name=\"list\"\r\n\r\n1\r\n--" + b + "\r\nContent-Disposition: form-data; name=\"files[0]\"; filename=\"" + name + "\"\r\nContent-Type: " + mime + "\r\n\r\n").getBytes("UTF-8"), tail = ("\r\n--" + b + "--\r\n").getBytes("UTF-8");
        HttpURLConnection h = to(c, "/api/device/capture"); h.setRequestMethod("POST"); h.setDoOutput(true); h.setRequestProperty("Content-Type", "multipart/form-data; boundary=" + b);
        h.setFixedLengthStreamingMode((int) (head.length + f.length() + tail.length));
        OutputStream o = h.getOutputStream(); o.write(head); InputStream in = new BufferedInputStream(new FileInputStream(f)); byte[] buf = new byte[65536]; int n; while ((n = in.read(buf)) > 0) o.write(buf, 0, n); in.close(); o.write(tail); o.close();
        return read(h);
    }
    /** Words into Capture – they wait there like a paper. */
    static String text(Context c, String t) throws Exception { return json(c, "/api/device/capture", new org.json.JSONObject().put("list", 1).put("text", t)); }
    /** Sent by mistake: set aside there, only while it still waits. */
    static String back(Context c, long id) throws Exception { return json(c, "/api/device/capture/" + id + "/back", new org.json.JSONObject()); }
    private static String json(Context c, String path, org.json.JSONObject b) throws Exception { HttpURLConnection h = to(c, path); h.setRequestMethod("POST"); h.setDoOutput(true); h.setRequestProperty("Content-Type", "application/json"); byte[] x = b.toString().getBytes("UTF-8"); h.setFixedLengthStreamingMode(x.length); OutputStream o = h.getOutputStream(); o.write(x); o.close(); return read(h); }
    /** The tool's own words out of an answer like: 422 {"message":"…"} */
    static String why(Exception e) { String m = String.valueOf(e.getMessage()); int i = m.indexOf('{'); if (i >= 0) try { return new org.json.JSONObject(m.substring(i)).optString("message", m); } catch (Exception x) { } java.util.regex.Matcher k = java.util.regex.Pattern.compile("\"message\":\"([^\"]+)").matcher(m); return k.find() ? k.group(1) : m.split(" ")[0]; }
}
